<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdjustmentEntry;
use App\Models\Appointment;
use App\Models\CashierShift;
use App\Models\Claim;
use App\Models\ClaimPayment;
use App\Models\CommissionStatement;
use App\Models\CreditNote;
use App\Models\DepreciationRun;
use App\Models\DoctorPayment;
use App\Models\Employee;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Package;
use App\Models\PackageSession;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\QueueEntry;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Visit;
use App\Services\BooksCheck;
use App\Services\CashBalance;
use App\Services\PatientCredit;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/**
 * Two people press at the same moment. Every request runs in a process of its own with its own database connection, through the real
 * route. The rows they need are held by a third connection until all of them are waiting, then let go, so the result does not depend
 * on luck. The rules for every pair: no money twice, no number twice, never an error page, and the one who comes second gets a message.
 *
 * The data must be really saved to be seen by the other processes, so there is no transaction around a test here: the class builds the
 * database itself, every test works in a clinic of its own, and the next class builds the database again.
 */
class TogetherTest extends TestCase
{
    use BillsPatients, MakesCommissions;

    private static bool $built = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pcntl_fork')) {
            $this->fail('These tests need the pcntl extension of PHP.');
        }
        if (! self::$built) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            self::$built = true;
        }

        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$built = false;
        RefreshDatabaseState::$migrated = false;     // what is saved here must not be seen by the next class
        parent::tearDownAfterClass();
    }

    // ── the meeting ─────────────────────────────────────────────────────

    /**
     * Send these requests at the same moment and give back their answers, in the same order.
     * They reach the held rows one after the other, so the first one in the list is the first to go on.
     *
     * @param  array<int, array{0: User, 1: string, 2: string, 3?: array}>  $requests  who, method, address, form
     * @param  array<int, string>  $hold  the rows to hold (select … from …), the organization when nothing else is given
     * @param  array{0: User, 1: string, 2: string, 3?: array}|null  $meanwhile  a request sent while the others wait; it may finish or wait too
     */
    private function together(array $requests, array $hold = [], ?array $meanwhile = null): array
    {
        $c = config('database.connections.'.config('database.default'));
        DB::disconnect();                            // a child must not share this connection

        $holder = new PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $holder->beginTransaction();
        foreach ($hold ?: [$this->organization()] as $rows) {
            $holder->query($rows.' for update')->fetchAll();
        }

        $waiting = fn () => (int) $holder->query("select count(*) from information_schema.processlist where db = database() and id <> connection_id() and command in ('Query', 'Execute')")->fetchColumn();
        $children = [];
        foreach ($requests as $i => $request) {
            $children[] = $this->send($request);
            $this->assertTrue($this->until(fn () => $waiting() >= $i + 1), 'Request '.($i + 1).' never waited for the held rows, so this test proves nothing. '.$this->early($children));
        }
        if ($meanwhile) {
            $children[] = $child = $this->send($meanwhile);
            $this->until(fn () => is_file($child['file'].'.done') || $waiting() >= count($requests) + 1);
        }
        $holder->rollBack();

        $answers = [];
        foreach ($children as $child) {
            pcntl_waitpid($child['pid'], $status);
            $answers[] = json_decode((string) file_get_contents($child['file']), true) ?? $this->fail('A request died without an answer.');
            @unlink($child['file']);
            @unlink($child['file'].'.done');
        }
        Cache::flush();

        return $answers;
    }

    private function organization(): string
    {
        return "select id from companies where id = {$this->company->id}";
    }

    /** One request in a process of its own. */
    private function send(array $request): array
    {
        $file = tempnam(sys_get_temp_dir(), 'together');
        $pid  = pcntl_fork();

        if ($pid === 0) {
            try {
                [$who, $method, $url] = $request;
                Cache::flush();                      // the guard against a double click is per person; here it is another person or another window
                $response = $this->actingAs(User::withoutGlobalScopes()->findOrFail($who->id))->{$method}($url, $request[3] ?? []);
                $errors   = session('errors')?->getBag('default')->all() ?? [];
                $answer   = [
                    'status' => $response->getStatusCode(), 'errors' => $errors, 'success' => session('success'),
                    'crash' => $response->getStatusCode() >= 500 ? mb_substr((string) $response->exception?->getMessage(), 0, 300) : null,
                    'message' => $errors[0] ?? session('error') ?? ($response->getStatusCode() >= 400 ? $response->exception?->getMessage() : null),
                ];
            } catch (\Throwable $e) {
                $answer = ['status' => 599, 'errors' => [], 'success' => null, 'crash' => $e->getMessage(), 'message' => null];
            }
            file_put_contents($file, json_encode($answer));
            touch($file.'.done');
            posix_kill(posix_getpid(), SIGKILL);     // leave without the closing work of the test runner
        }

        return ['pid' => $pid, 'file' => $file];
    }

    private function until(callable $true, float $seconds = 8): bool
    {
        $seen = 0;
        for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(20000)) {
            $seen = $true() ? $seen + 1 : 0;
            if ($seen >= 5) {
                return true;
            }
        }

        return false;
    }

    private function early(array $children): string
    {
        return collect($children)->map(fn ($c) => (string) @file_get_contents($c['file']))->filter()->implode(' | ');
    }

    // ── what must be true afterwards ────────────────────────────────────

    private function saved(array $answer): bool
    {
        return $answer['status'] < 400 && $answer['message'] === null;
    }

    private function assertNoCrash(array $answers): void
    {
        foreach ($answers as $i => $a) {
            $this->assertNull($a['crash'], 'Person '.($i + 1)." got an error page: {$a['crash']}");
        }
    }

    /** Both did different work: both succeed. */
    private function assertBothSaved(array $answers): void
    {
        $this->assertNoCrash($answers);
        foreach ($answers as $i => $a) {
            $this->assertTrue($this->saved($a), 'Person '.($i + 1).' was refused: '.$a['message']);
        }
        $this->assertBooks();
    }

    /** Both did the same work: one succeeds and the other one is told why not. */
    private function assertOneSaved(array $answers): void
    {
        $this->assertNoCrash($answers);
        $this->assertCount(1, array_filter($answers, $this->saved(...)), 'Exactly one may succeed: '.json_encode($answers));
        foreach ($answers as $a) {
            $this->assertTrue($this->saved($a) || trim((string) $a['message']) !== '', 'The one who was refused was not told why.');
        }
        $this->assertBooks();
    }

    private function assertBooks(): void
    {
        $bad = array_values(array_filter(BooksCheck::run($this->company->id)['checks'], fn ($c) => ! $c['ok']));
        $this->assertSame([], $bad, 'The books do not agree any more.');

        foreach (['1000', '1010'] as $code) {
            $this->assertGreaterThanOrEqual(-0.004, CashBalance::ledger($this->company->id, null, $code), "Account {$code} is below zero.");
        }
        foreach (['journal_entries', 'invoices', 'payments', 'cashier_shifts', 'credit_notes'] as $table) {
            $twice = DB::table($table)->where('company_id', $this->company->id)->whereNotNull('number')->groupBy('number')->havingRaw('count(*) > 1')->pluck('number')->all();
            $this->assertSame([], $twice, "A number was given twice in {$table}.");
        }
    }

    // ── the stage ───────────────────────────────────────────────────────

    /** Someone at a till, with an open shift. */
    private function till(UserRole $role = UserRole::Cashier, float $float = 0): User
    {
        $user = $this->signIn($role);
        $this->openShift($float);

        return $user;
    }

    private function form(string $url, array $body = []): void
    {
        Cache::flush();
        $this->post($url, $body)->assertSessionHasNoErrors()->assertRedirect();
    }

    private function advance(Patient $patient, float $amount): void
    {
        $this->form("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => $amount]);
    }

    /** A package of these sessions, sold to a new patient and paid in full by the signed-in person. */
    private function soldPackage(int $sessions = 1, float $price = 300): PatientPackage
    {
        $service = $this->service($price / $sessions, 'derm');
        $package = Package::create(['company_id' => $this->company->id, 'name' => 'Laser '.uniqid(), 'service_id' => $service->id, 'sessions' => $sessions, 'price' => $price, 'is_active' => true]);
        $this->form('/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => $package->id]);
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->form("/invoices/{$invoice->id}/issue");
        $this->form("/invoices/{$invoice->id}/payments", ['method' => 'cash', 'amount' => $price]);

        return PatientPackage::query()->where('invoice_id', $invoice->id)->firstOrFail();
    }

    /** An insurer's claim for one invoice of this price, answered "all approved" by the signed-in person. */
    private function approvedClaim(float $price = 500): Claim
    {
        $contract = $this->insurer('Insurer '.uniqid());
        $invoice  = $this->insuredInvoice($contract, [[$this->service($price)]]);
        $this->form('/claims', ['insurer_id' => $contract->insurer_id, 'invoice_ids' => [$invoice->id]]);
        $claim = Claim::query()->latest('id')->firstOrFail();
        $this->form("/claims/{$claim->id}/submit");
        $line = $claim->lines()->firstOrFail();
        $this->form("/claims/{$claim->id}/respond", ['answers' => [['claim_invoice_id' => $line->id, 'approved' => (float) $line->claimed]]]);

        return $claim->refresh();
    }

    /** An adjustment entry somebody else wrote, waiting for approval. */
    private function pendingAdjustment(string $date): AdjustmentEntry
    {
        $adj = AdjustmentEntry::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'number' => 'AJ-'.uniqid(), 'series_ym' => 202611, 'seq' => 1 + (int) AdjustmentEntry::query()->max('seq'), 'entry_date' => $date,
            'memo' => 'Electricity', 'status' => 'pending', 'created_by' => $this->makeUser(UserRole::Accountant, $this->company)->id]);
        foreach ([['5200', 100, 0], ['2010', 0, 100]] as [$code, $debit, $credit]) {
            $adj->lines()->create(['company_id' => $this->company->id, 'account_code' => $code, 'debit' => $debit, 'credit' => $credit]);
        }

        return $adj;
    }

    private function category(): ExpenseCategory
    {
        return ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'name' => 'Rent'], ['account_code' => '5200']);
    }

    private function booking(User $doctor, ?Patient $patient = null): array
    {
        return ['patient_id' => ($patient ?? $this->patient())->id, 'doctor_id' => $doctor->id, 'date' => '2026-11-02', 'time' => '12:00', 'duration_minutes' => 20];
    }

    // ── the control: one after the other ────────────────────────────────

    public function test_control_the_same_payment_one_after_the_other_is_refused_with_a_message(): void
    {
        $a = $this->till();
        $invoice = $this->issuedInvoice([[$this->service(300)]]);
        $b = $this->till();

        $this->actingAs($a);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 300])->assertSessionHasNoErrors();
        $this->actingAs($b);
        $this->pay($invoice, ['method' => 'cash', 'amount' => 300])->assertSessionHasErrors('amount');
        $this->assertBooks();
    }

    // ── the calendar and the queue ──────────────────────────────────────

    public function test_two_people_cannot_book_the_same_slot_of_a_doctor(): void
    {
        $doctor = $this->doctor();
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];

        $answers = $this->together([[$a, 'post', '/appointments', $this->booking($doctor)], [$b, 'post', '/appointments', $this->booking($doctor)]], ["select id from users where id = {$doctor->id}"]);

        $this->assertOneSaved($answers);
        $this->assertSame(1, Appointment::query()->where('doctor_id', $doctor->id)->count());
    }

    public function test_one_patient_is_not_booked_with_two_doctors_at_the_same_time(): void
    {
        $patient = $this->patient();
        [$one, $two] = [$this->doctor('One'), $this->doctor('Two')];
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];

        $answers = $this->together([[$a, 'post', '/appointments', $this->booking($one, $patient)], [$b, 'post', '/appointments', $this->booking($two, $patient)]],
            [$this->organization(), "select id from patients where id = {$patient->id}"]);

        $this->assertOneSaved($answers);
        $this->assertSame(1, Appointment::query()->where('patient_id', $patient->id)->count());
    }

    public function test_a_check_in_and_a_new_booking_of_the_same_doctor_do_not_block_each_other(): void
    {
        $doctor = $this->doctor();
        $first  = Appointment::factory()->create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id, 'starts_at' => '2026-11-02 10:20:00', 'ends_at' => '2026-11-02 10:40:00', 'duration_minutes' => 20, 'status' => 'booked']);
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];

        // each has what the other one needs next: the booking has the doctor, the check-in has the organization
        $answers = $this->together([[$a, 'post', '/appointments', $this->booking($doctor)], [$b, 'post', '/queue/checkin', ['appointment_id' => $first->id]]],
            ['select id from appointments where id > 0', 'select id from queue_entries where id >= 0']);

        $this->assertBothSaved($answers);
        $this->assertSame([2, 1], [Appointment::query()->where('doctor_id', $doctor->id)->count(), QueueEntry::query()->where('doctor_id', $doctor->id)->count()]);
    }

    public function test_the_same_arrival_is_checked_in_once(): void
    {
        $doctor = $this->doctor();
        $patient = $this->patient();
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];
        $form = ['patient_id' => $patient->id, 'doctor_id' => $doctor->id];

        $this->assertOneSaved($this->together([[$a, 'post', '/queue/checkin', $form], [$b, 'post', '/queue/checkin', $form]]));
        $this->assertSame(1, QueueEntry::query()->where('patient_id', $patient->id)->count());
    }

    public function test_two_people_opening_the_visit_of_one_arrival_get_one_visit(): void
    {
        $doctor = $this->signIn(UserRole::Doctor);
        $nurse  = $this->signIn(UserRole::Nurse);
        $desk   = $this->signIn(UserRole::Receptionist);
        $this->form('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $doctor->id]);
        $entry = QueueEntry::query()->latest('id')->firstOrFail();

        $answers = $this->together([[$doctor, 'post', "/queue/{$entry->id}/visit"], [$nurse, 'post', "/queue/{$entry->id}/visit"]], ["select id from queue_entries where id = {$entry->id}"]);

        $this->assertBothSaved($answers);
        $this->assertSame(1, Visit::query()->where('queue_entry_id', $entry->id)->count());
    }

    public function test_two_people_registering_patients_get_two_numbers(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];
        $form = fn (string $name, string $phone) => ['name' => $name, 'gender' => 'F', 'phone' => $phone, 'payer_type' => 'cash'];

        $this->assertBothSaved($this->together([[$a, 'post', '/patients', $form('Mona Ali', '01012345678')], [$b, 'post', '/patients', $form('Huda Sami', '01112345678')]]));
        $this->assertCount(2, Patient::query()->pluck('code')->unique());
    }

    private function openVisitOf(): Visit
    {
        return Visit::create(['company_id' => $this->company->id, 'branch_id' => DB::table('branches')->where('company_id', $this->company->id)->value('id'), 'patient_id' => $this->patient()->id,
            'doctor_id' => $this->doctor()->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
    }

    public function test_two_doctors_write_their_first_prescription_at_the_same_moment(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        [$v, $w] = [$this->openVisitOf(), $this->openVisitOf()];
        $drugs = fn (string $d) => ['items' => [['drug' => $d], ['drug' => $d.' forte']]];

        $this->assertBothSaved($this->together([[$a, 'put', "/visits/{$v->id}/prescriptions", $drugs('Panadol')], [$b, 'put', "/visits/{$w->id}/prescriptions", $drugs('Augmentin')]]));
        $this->assertSame(4, DB::table('visit_prescriptions')->whereIn('visit_id', [$v->id, $w->id])->count());
    }

    public function test_nothing_is_added_to_a_visit_that_was_just_finished(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $visit = $this->openVisitOf();

        $answers = $this->together([[$a, 'post', "/visits/{$visit->id}/finish"], [$b, 'put', "/visits/{$visit->id}/orders", ['service_ids' => [$this->service(180, 'lab')->id]]]]);

        $this->assertOneSaved($answers);
        $this->assertSame(['finished', 0], [$visit->refresh()->status, DB::table('visit_orders')->where('visit_id', $visit->id)->count()]);
    }

    public function test_a_lab_request_is_not_removed_while_it_is_being_started(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $this->form('/lab', ['patient_id' => $this->patient()->id, 'service_id' => $this->service(180, 'lab')->id]);
        $id = DB::table('investigations')->where('company_id', $this->company->id)->max('id');

        $answers = $this->together([[$a, 'post', "/investigations/{$id}/start"], [$b, 'delete', "/investigations/{$id}"]]);

        $this->assertOneSaved($answers);
        $this->assertSame([1, 1], [DB::table('investigations')->where('id', $id)->count(), Invoice::query()->count()], 'The request and its bill are both there.');
    }

    public function test_one_file_of_patients_is_added_once(): void
    {
        $a = $this->signIn(UserRole::Owner);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('list.csv', "English name,Gender,Phone\nSara Adel,F,01001234567\nOmar Said,M,01112345678\n");
        $to = (string) $this->post('/imports/patients/preview', ['file' => $file])->headers->get('Location');
        $this->assertSame(1, preg_match('/token=([a-f0-9]{32})/', $to, $m), $to);
        $send = [$a, 'post', '/imports/patients/commit', ['token' => $m[1]]];

        $answers = $this->together([$send, $send]);

        $this->assertSame(2, Patient::query()->count(), json_encode($answers));
        $this->assertOneSaved($answers);
    }

    public function test_a_lab_request_started_by_two_is_charged_once(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $this->form('/lab', ['patient_id' => $this->patient()->id, 'service_id' => $this->service(180, 'lab')->id]);
        $id = DB::table('investigations')->where('company_id', $this->company->id)->max('id');

        $answers = $this->together([[$a, 'post', "/investigations/{$id}/start"], [$b, 'post', "/investigations/{$id}/start"]], ["select id from investigations where id = {$id}"]);

        $this->assertNoCrash($answers);              // both may be told that it was taken: it was
        $this->assertSame([1, 180.0], [Invoice::query()->count(), (float) Invoice::query()->sum('total')], 'One bill for one test.');
    }

    public function test_a_result_is_not_changed_by_somebody_who_saves_while_it_is_being_released(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $service = $this->service(180, 'lab');
        $this->form('/lab', ['patient_id' => $this->patient()->id, 'service_id' => $service->id]);
        $id = DB::table('investigations')->where('company_id', $this->company->id)->max('id');
        $this->form("/investigations/{$id}/start");
        $result = DB::table('investigation_results')->where('investigation_id', $id)->value('id');

        $answers = $this->together([
            [$a, 'post', "/investigations/{$id}/release", ['values' => [$result => '13'], 'comment' => 'Released']],
            [$b, 'put', "/investigations/{$id}", ['values' => [$result => '9'], 'comment' => 'Typed late']],
        ], ["select id from investigations where id = {$id}"]);

        $this->assertOneSaved($answers);
        $this->assertSame(['13', 'Released'], [DB::table('investigation_results')->where('id', $result)->value('value'), DB::table('investigations')->where('id', $id)->value('comment')]);
    }

    public function test_a_patient_taken_off_the_queue_is_not_moved_on_at_the_same_moment(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];
        $this->form('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor()->id]);
        $id = QueueEntry::query()->latest('id')->value('id');

        $this->assertOneSaved($this->together([[$a, 'post', "/queue/{$id}/leave"], [$b, 'post', "/queue/{$id}/move", ['from' => 'waiting']]], ["select id from queue_entries where id = {$id}"]));
        $this->assertSame('left', QueueEntry::query()->whereKey($id)->value('status'));
    }

    public function test_a_patient_moved_on_by_two_goes_one_step(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Receptionist), $this->signIn(UserRole::Receptionist)];
        $this->form('/queue/checkin', ['patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor()->id]);
        $id = QueueEntry::query()->latest('id')->value('id');

        $this->assertOneSaved($this->together([[$a, 'post', "/queue/{$id}/move", ['from' => 'waiting']], [$b, 'post', "/queue/{$id}/move", ['from' => 'waiting']]], ["select id from queue_entries where id = {$id}"]));
        $this->assertSame('vitals', QueueEntry::query()->whereKey($id)->value('status'));
    }

    public function test_a_visit_finished_by_two_has_one_bill(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $visit = Visit::create(['company_id' => $this->company->id, 'branch_id' => DB::table('branches')->where('company_id', $this->company->id)->value('id'), 'patient_id' => $this->patient()->id, 'doctor_id' => $this->doctor()->id, 'visit_date' => '2026-11-02', 'status' => 'open']);
        Cache::flush();
        $this->put("/visits/{$visit->id}/services", ['items' => [['service_id' => $this->service(300)->id, 'quantity' => 1]]])->assertSessionHasNoErrors();

        $answers = $this->together([[$a, 'post', "/visits/{$visit->id}/finish"], [$b, 'post', "/visits/{$visit->id}/finish"]], ["select id from visits where id = {$visit->id}"]);

        $this->assertNoCrash($answers);
        $this->assertSame(1, Invoice::query()->where('visit_id', $visit->id)->count(), 'One bill for one visit.');
    }

    // ── two different things of the same kind: both succeed, with two numbers ──

    /** @return array<string, array{0: string}> */
    public static function pairs(): array
    {
        return collect(['invoices issued', 'payments on two invoices', 'advances', 'credits given back', 'credit notes', 'receipts voided', 'invoices set back to draft', 'invoices cancelled',
            'sessions of two packages', 'sessions undone', 'packages cancelled', 'packages sold', 'claims paid', 'claim payments voided', 'claim write-offs', 'shifts opened', 'shifts closed with a difference',
            'expenses', 'bills of suppliers', 'adjustments approved', 'a payment and an expense', 'a payment and a session', 'an invoice issued and a payment', 'a credit note and a shift closed'])
            ->mapWithKeys(fn ($k) => [$k => [$k]])->all();
    }

    #[DataProvider('pairs')]
    public function test_two_at_the_same_moment(string $kind): void
    {
        $this->company->update(['settings' => array_replace($this->company->settings ?? [], ['refund_limit_staff' => 100000])]);
        $b = $this->till(UserRole::Owner, 5000);
        $a = $this->till(UserRole::Owner, 5000);
        $this->advance($this->patient(), 4000);      // money in the drawer and in the books

        $post = fn (User $who, string $url, array $body = []) => [$who, 'post', $url, $body];
        $issued = fn () => $this->issuedInvoice([[$this->service(300)]]);
        $payment = function (User $who) use ($issued, $post) {
            return $post($who, "/invoices/{$issued()->id}/payments", ['method' => 'cash', 'amount' => 300]);
        };
        $expense = fn (User $who) => $post($who, '/expenses', ['expense_date' => '2026-11-02', 'category_id' => $this->category()->id, 'description' => 'Rent', 'net' => 100, 'paid_from' => 'cash', 'drawer' => 'safe']);
        $session = fn (User $who) => $post($who, "/packages/{$this->soldPackage(2)->id}/sessions");
        $note = function (User $who) use ($issued, $post) {
            $i = $issued();

            return $post($who, "/invoices/{$i->id}/credit-notes", ['lines' => [['invoice_line_id' => $i->lines()->value('id'), 'quantity' => 1]], 'reason' => 'Wrong service']);
        };
        $draft = function (User $who) use ($post) {
            $this->form('/invoices', ['patient_id' => $this->patient()->id]);
            $i = Invoice::query()->latest('id')->firstOrFail();
            $this->putJson("/invoices/{$i->id}", ['lines' => [['service_id' => $this->service(300)->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();

            return $post($who, "/invoices/{$i->id}/issue");
        };
        $close = fn (User $who) => $post($who, '/cashier/shifts/'.CashierShift::query()->where('cashier_id', $who->id)->value('id').'/close', ['counted_cash' => 20000]);

        $make = match ($kind) {
            'invoices issued'             => $draft,
            'payments on two invoices'    => $payment,
            'advances'                    => fn (User $who) => $post($who, "/patients/{$this->patient()->id}/advances", ['method' => 'cash', 'amount' => 100]),
            'credits given back'          => function (User $who) use ($post) {
                $p = $this->patient();
                $this->advance($p, 100);

                return $post($who, "/patients/{$p->id}/credit-refunds", ['method' => 'cash', 'amount' => 100]);
            },
            'credit notes'                => $note,
            'receipts voided'             => function (User $who) use ($post) {
                $this->advance($this->patient(), 100);

                return $post($who, '/payments/'.Payment::query()->max('id').'/void', ['reason' => 'Mistake']);
            },
            'invoices set back to draft'  => fn (User $who) => $post($who, "/invoices/{$issued()->id}/draft"),
            'invoices cancelled'          => fn (User $who) => $post($who, "/invoices/{$issued()->id}/cancel", ['reason' => 'Mistake']),
            'sessions of two packages'    => $session,
            'sessions undone'             => function (User $who) use ($post) {
                $this->form("/packages/{$this->soldPackage(2)->id}/sessions");

                return $post($who, '/package-sessions/'.PackageSession::query()->max('id').'/void', ['reason' => 'Mistake']);
            },
            'packages cancelled'          => function (User $who) use ($post) {
                $service = $this->service(300, 'derm', true);
                $package = Package::create(['company_id' => $this->company->id, 'name' => 'With VAT '.uniqid(), 'service_id' => $service->id, 'sessions' => 2, 'price' => 600, 'is_active' => true]);
                $this->form('/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => $package->id]);
                $i = Invoice::query()->latest('id')->firstOrFail();
                $this->putJson("/invoices/{$i->id}", ['lines' => [['package_id' => $package->id, 'quantity' => 1]], 'discount_type' => 'amount', 'discount_value' => 60, 'discount_reason' => 'Offer'])->assertOk();
                $this->form("/invoices/{$i->id}/issue");
                $this->form("/invoices/{$i->id}/payments", ['method' => 'cash', 'amount' => $i->refresh()->due()]);

                return $post($who, '/packages/'.PatientPackage::query()->where('invoice_id', $i->id)->value('id').'/cancel', ['reason' => 'Travels']);
            },
            'packages sold'               => function (User $who) use ($post) {
                $package = Package::create(['company_id' => $this->company->id, 'name' => 'Laser '.uniqid(), 'service_id' => $this->service(100, 'derm')->id, 'sessions' => 3, 'price' => 300, 'is_active' => true]);

                return $post($who, '/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => $package->id]);
            },
            'claims paid'                 => fn (User $who) => $post($who, "/claims/{$this->approvedClaim()->id}/pay", ['method' => 'transfer']),
            'claim payments voided'       => function (User $who) use ($post) {
                $this->form("/claims/{$this->approvedClaim()->id}/pay", ['method' => 'transfer']);

                return $post($who, '/claim-payments/'.ClaimPayment::query()->max('id').'/void', ['reason' => 'Mistake']);
            },
            'claim write-offs'            => function (User $who) use ($post) {
                $claim = $this->approvedClaim();

                return $post($who, "/claims/{$claim->id}/writeoff", ['claim_invoice_id' => $claim->lines()->value('id'), 'amount' => 50, 'reason' => 'Too small']);
            },
            'shifts opened'               => fn (User $who) => $post($this->signIn(UserRole::Cashier), '/cashier/shifts', ['opening_float' => 0]),
            'shifts closed with a difference' => $close,
            'expenses'                    => $expense,
            'bills of suppliers'          => fn (User $who) => $post($who, '/bills', ['supplier_id' => Supplier::create(['company_id' => $this->company->id, 'name' => 'Supplier '.uniqid()])->id, 'bill_date' => '2026-11-02',
                'lines' => [['category_id' => $this->category()->id, 'description' => 'Gloves', 'amount' => 200]]]),
            'adjustments approved'        => function (User $who) use ($post) {
                $adj = $this->pendingAdjustment('2026-11-02');

                return $post($who, "/auditor/closing/adjustments/{$adj->id}/approve");
            },
            'a payment and an expense'        => [$payment, $expense],
            'a payment and a session'         => [$payment, $session],
            'an invoice issued and a payment' => [$draft, $payment],
            'a credit note and a shift closed' => [$note, $close],
        };

        [$one, $two] = is_array($make) ? $make : [$make, $make];
        $requests = [$one($a), $two($b)];
        $entries  = JournalEntry::query()->count();

        $this->assertBothSaved($this->together($requests));
        $this->assertSame(match ($kind) { 'shifts opened', 'packages sold' => 0, default => 2 }, JournalEntry::query()->count() - $entries, 'Each of the two has its own entry.');
    }

    // ── the same thing twice ────────────────────────────────────────────

    public function test_the_same_draft_is_issued_once(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Accountant)];
        $this->form('/invoices', ['patient_id' => $this->patient()->id]);
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->putJson("/invoices/{$invoice->id}", ['lines' => [['service_id' => $this->service(300)->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/issue"], [$b, 'post', "/invoices/{$invoice->id}/issue"]]);

        $this->assertSame(300.0, $this->ledger('1100'), 'The patient owes the invoice once.');
        $this->assertOneSaved($answers);
    }

    public function test_the_same_package_invoice_issued_by_two_makes_one_package(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::BranchManager)];
        $service = $this->service(300, 'derm');
        $package = Package::create(['company_id' => $this->company->id, 'name' => 'Laser', 'service_id' => $service->id, 'sessions' => 6, 'price' => 1800, 'is_active' => true]);
        $this->form('/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => $package->id]);
        $invoice = Invoice::query()->latest('id')->firstOrFail();

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/issue"], [$b, 'post', "/invoices/{$invoice->id}/issue"]]);

        $this->assertSame(1, PatientPackage::query()->where('invoice_id', $invoice->id)->count(), 'One package was sold.');
        $this->assertOneSaved($answers);
    }

    public function test_an_invoice_is_not_paid_twice_from_two_tills(): void
    {
        [$a, $b] = [$this->till(), $this->till()];
        $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(300)]]);
        $form = ['method' => 'cash', 'amount' => 300];

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/payments", $form], [$b, 'post', "/invoices/{$invoice->id}/payments", $form]], ["select id from invoices where id = {$invoice->id}"]);

        $this->assertOneSaved($answers);
        $this->assertSame([300.0, 1], [(float) $invoice->refresh()->paid_amount, Payment::query()->where('invoice_id', $invoice->id)->count()]);
    }

    public function test_an_invoice_paid_and_cancelled_at_the_same_moment_is_one_or_the_other(): void
    {
        $a = $this->till();
        $owner = $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(300)]]);

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/payments", ['method' => 'cash', 'amount' => 300]], [$owner, 'post', "/invoices/{$invoice->id}/cancel", ['reason' => 'Mistake']]],
            [$this->organization(), "select id from invoices where id = {$invoice->id}"]);

        $this->assertSame('issued', $invoice->refresh()->status, 'The invoice was paid first, so it cannot be cancelled: '.json_encode($answers));
        $this->assertOneSaved($answers);
    }

    public function test_an_invoice_paid_and_set_back_to_draft_at_the_same_moment_is_one_or_the_other(): void
    {
        $a = $this->till();
        $owner = $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(300)]]);

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/payments", ['method' => 'cash', 'amount' => 300]], [$owner, 'post', "/invoices/{$invoice->id}/draft"]],
            [$this->organization(), "select id from invoices where id = {$invoice->id}"]);

        $this->assertSame('issued', $invoice->refresh()->status, 'The invoice was paid first, so it stays issued: '.json_encode($answers));
        $this->assertOneSaved($answers);
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function undoing(): array
    {
        return ['set back to draft' => ['draft', []], 'cancelled' => ['cancel', ['reason' => 'Mistake']]];
    }

    #[DataProvider('undoing')]
    public function test_an_issued_invoice_is_undone_once(string $action, array $form): void
    {
        [$a, $b] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $invoice = $this->issuedInvoice([[$this->service(300)]]);

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/{$action}", $form], [$b, 'post', "/invoices/{$invoice->id}/{$action}", $form]], [$this->organization(), "select id from invoices where id = {$invoice->id}"]);

        $this->assertSame(2, JournalEntry::query()->count(), 'The invoice and one reversal.');
        $this->assertOneSaved($answers);
    }

    public function test_a_receipt_is_voided_once(): void
    {
        $a = $this->till(UserRole::Owner);
        $b = $this->signIn(UserRole::Owner);
        $this->actingAs($a);
        $invoice = $this->issuedInvoice([[$this->service(300)]]);
        $this->collect($invoice, 100);
        $this->collect($invoice, 200);
        $payment = Payment::query()->where('invoice_id', $invoice->id)->where('amount', 100)->firstOrFail();

        $answers = $this->together([[$a, 'post', "/payments/{$payment->id}/void", ['reason' => 'Mistake']], [$b, 'post', "/payments/{$payment->id}/void", ['reason' => 'Mistake']]], [$this->organization(), "select id from payments where id = {$payment->id}"]);

        $this->assertSame(200.0, (float) $invoice->refresh()->paid_amount);
        $this->assertOneSaved($answers);
    }

    public function test_a_credit_note_of_the_same_line_is_given_once(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $invoice = $this->issuedInvoice([[$this->service(300)]]);
        $form = ['lines' => [['invoice_line_id' => $invoice->lines()->value('id'), 'quantity' => 1]], 'reason' => 'Wrong service'];

        $this->assertOneSaved($this->together([[$a, 'post', "/invoices/{$invoice->id}/credit-notes", $form], [$b, 'post', "/invoices/{$invoice->id}/credit-notes", $form]], ["select id from invoices where id = {$invoice->id}"]));
        $this->assertSame(1, CreditNote::query()->count());
    }

    // ── a patient's credit ──────────────────────────────────────────────

    public function test_the_same_credit_is_not_used_on_two_invoices(): void
    {
        $patient = $this->patient();
        [$a, $b] = [$this->till(), $this->till(UserRole::Owner)];
        $this->advance($patient, 100);
        [$one, $two] = [$this->issuedInvoice([[$this->service(100)]], [], $patient), $this->issuedInvoice([[$this->service(100)]], [], $patient)];

        $answers = $this->together([[$a, 'post', "/invoices/{$one->id}/payments", ['credit_amount' => 100]], [$b, 'post', "/invoices/{$two->id}/payments", ['credit_amount' => 100]]]);

        $this->assertSame(0.0, PatientCredit::balance($patient->id), 'He had a credit of 100 and used it once.');
        $this->assertOneSaved($answers);
    }

    public function test_the_same_credit_is_not_given_back_twice(): void
    {
        $patient = $this->patient();
        [$a, $b] = [$this->till(UserRole::Owner, 500), $this->till(UserRole::Owner, 500)];
        $this->advance($this->patient(), 500);
        $this->advance($patient, 100);
        $this->actingAs($a);
        $this->advance($this->patient(), 500);
        $form = ['method' => 'cash', 'amount' => 100];

        $answers = $this->together([[$a, 'post', "/patients/{$patient->id}/credit-refunds", $form], [$b, 'post', "/patients/{$patient->id}/credit-refunds", $form]]);

        $this->assertSame(0.0, PatientCredit::balance($patient->id), 'He had a credit of 100 and got it back once.');
        $this->assertOneSaved($answers);
    }

    public function test_an_advance_is_not_voided_while_it_is_being_used(): void
    {
        $patient = $this->patient();
        $a = $this->till(UserRole::Owner);
        $b = $this->signIn(UserRole::Owner);
        $this->actingAs($a);
        $this->advance($patient, 100);
        $advance = Payment::query()->latest('id')->firstOrFail();
        $invoice = $this->issuedInvoice([[$this->service(100)]], [], $patient);

        $answers = $this->together([[$a, 'post', "/invoices/{$invoice->id}/payments", ['credit_amount' => 100]], [$b, 'post', "/payments/{$advance->id}/void", ['reason' => 'Mistake']]]);

        $this->assertSame(0.0, PatientCredit::balance($patient->id), json_encode($answers));
        $this->assertOneSaved($answers);
    }

    public function test_a_visit_is_opened_again_once(): void
    {
        $a     = $this->signIn(UserRole::Owner);
        $b     = $this->signIn(UserRole::BranchManager);
        $visit = \App\Models\Visit::create(['company_id' => $this->company->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $this->makeUser(UserRole::Doctor, $this->company)->id, 'visit_date' => today(), 'status' => 'finished']);

        $answers = $this->together([[$a, 'post', "/visits/{$visit->id}/reopen"], [$b, 'post', "/visits/{$visit->id}/reopen"]]);

        $this->assertNoCrash($answers);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'visit.reopened')->count());
    }

    public function test_a_filed_vat_month_is_opened_again_once(): void
    {
        $this->company->update(['features' => array_merge($this->company->features ?? [], ['vat' => true])]);
        $a = $this->signIn(UserRole::Owner);
        $b = $this->makeUser(UserRole::Owner, $this->company);
        \App\Services\TaxService::file($a, 2026, 10);
        $form = ['month' => '2026-10', 'reason' => 'A bill came late'];

        $answers = $this->together([[$a, 'post', '/tax/reopen', $form], [$b, 'post', '/tax/reopen', $form]], ['select id from tax_filings']);

        $this->assertNoCrash($answers);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'tax.vat_reopened')->count());
    }

    public function test_an_organization_is_deleted_once(): void
    {
        $boss = User::factory()->create(['role' => UserRole::SuperAdmin, 'company_id' => null, 'branch_id' => null]);
        $form = ['confirm_name' => $this->company->name];

        $answers = $this->together([[$boss, 'delete', "/platform/organizations/{$this->company->id}", $form], [$boss, 'delete', "/platform/organizations/{$this->company->id}", $form]]);

        $this->assertNoCrash($answers);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'org.deleted')->count());
    }

    public function test_a_document_is_removed_once(): void
    {
        $patient = $this->patient();
        $first   = $this->signIn(UserRole::Owner);
        $second  = $this->signIn(UserRole::BranchManager);
        $doc     = \App\Models\PatientDocument::create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'name' => 'cbc.pdf', 'path' => 'nowhere/cbc.pdf', 'size' => 1, 'mime' => 'application/pdf', 'uploaded_by' => $first->id]);
        $url     = "/patients/{$patient->id}/documents/{$doc->id}";

        $answers = $this->together([[$first, 'delete', $url], [$second, 'delete', $url]], ["select id from patient_documents where id = {$doc->id}"]);

        $this->assertNoCrash($answers);
        $this->assertSame(1, DB::table('audit_logs')->where('event', 'patient.document_removed')->count());
    }

    // ── the drawer ──────────────────────────────────────────────────────

    public function test_the_same_shift_is_closed_once(): void
    {
        $cashier = $this->till();
        $this->advance($this->patient(), 100);
        $shift = CashierShift::query()->where('cashier_id', $cashier->id)->firstOrFail();
        $manager = $this->signIn(UserRole::BranchManager);

        $answers = $this->together([[$cashier, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => 80]], [$manager, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => 80]]], [$this->organization(), "select id from cashier_shifts where id = {$shift->id}"]);

        $this->assertSame(80.0, $this->ledger('1000'), 'A shortage of 20 is written off once.');
        $this->assertOneSaved($answers);
    }

    public function test_one_person_does_not_get_two_open_shifts_from_two_windows(): void
    {
        $cashier = $this->signIn(UserRole::Cashier);

        $answers = $this->together([[$cashier, 'post', '/cashier/shifts', ['opening_float' => 0]], [$cashier, 'post', '/cashier/shifts', ['opening_float' => 100]]]);

        $this->assertSame(1, CashierShift::query()->where('cashier_id', $cashier->id)->where('status', 'open')->count());
        $this->assertOneSaved($answers);
    }

    public function test_a_payment_does_not_land_in_a_shift_that_was_just_closed(): void
    {
        $cashier = $this->till();
        $shift = CashierShift::query()->where('cashier_id', $cashier->id)->firstOrFail();
        $manager = $this->signIn(UserRole::Owner);
        $invoice = $this->issuedInvoice([[$this->service(300)]]);

        // the payment is on its way when the manager counts an empty drawer and closes the shift
        $answers = $this->together([[$cashier, 'post', "/invoices/{$invoice->id}/payments", ['method' => 'cash', 'amount' => 300]]], [], [$manager, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => 0]]);

        $this->assertNoCrash($answers);
        $shift->refresh();
        $inDrawer = (float) Payment::query()->where('shift_id', $shift->id)->where('status', 'posted')->sum('amount');
        $this->assertTrue($shift->isOpen() || abs((float) $shift->expected_cash - $inDrawer) < 0.005, "The shift was closed with {$shift->expected_cash} expected, and it holds receipts of {$inDrawer}.");
        $this->assertBooks();
    }

    public function test_the_last_cash_is_not_paid_out_twice(): void
    {
        $patient = $this->patient();
        $cashier = $this->till(UserRole::Owner);
        $this->advance($patient, 100);
        $accountant = $this->signIn(UserRole::Accountant);

        $answers = $this->together([
            [$accountant, 'post', '/expenses', ['expense_date' => '2026-11-02', 'category_id' => $this->category()->id, 'description' => 'Rent', 'net' => 100, 'paid_from' => 'cash', 'drawer' => 'safe']],
            [$cashier, 'post', "/patients/{$patient->id}/credit-refunds", ['method' => 'cash', 'amount' => 100]],
        ]);

        $this->assertGreaterThanOrEqual(0.0, $this->ledger('1000'), 'Cash never goes below zero.');
        $this->assertOneSaved($answers);
    }

    public function test_an_expense_from_a_drawer_and_the_closing_of_its_shift_are_charged_once(): void
    {
        $cashier = $this->till(UserRole::Owner);
        $shift   = \App\Models\CashierShift::withoutGlobalScopes()->where('cashier_id', $cashier->id)->firstOrFail();
        $this->advance($this->patient(), 1000);
        $drawer  = \App\Services\PaymentService::totals($shift)['expected'];
        $accountant = $this->signIn(UserRole::Accountant);

        // whoever is first, the drawer was 400 short of its receipts and the expense explains it
        $this->together([
            [$accountant, 'post', '/expenses', ['expense_date' => now()->toDateString(), 'category_id' => $this->category()->id, 'description' => 'Rent', 'net' => 400, 'paid_from' => 'cash', 'drawer' => (string) $shift->id]],
            [$cashier, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => $drawer - 400]],
        ], ["select id from companies where id = {$this->company->id}"]);

        $this->assertSame('closed', $shift->refresh()->status);
        $this->assertSame([600.0, 0.0], [$this->ledger('1000'), $this->ledger('5910')]);
    }

    public function test_voiding_an_expense_and_closing_its_shift_leave_what_was_counted(): void
    {
        $cashier = $this->till(UserRole::Owner);
        $shift   = CashierShift::withoutGlobalScopes()->where('cashier_id', $cashier->id)->firstOrFail();
        $this->advance($this->patient(), 1000);
        $drawer  = \App\Services\PaymentService::totals($shift)['expected'];
        $accountant = $this->signIn(UserRole::Accountant);
        $this->actingAs($accountant)->post('/expenses', ['expense_date' => now()->toDateString(), 'category_id' => $this->category()->id, 'description' => 'Rent', 'net' => 400, 'paid_from' => 'cash', 'drawer' => (string) $shift->id])->assertSessionHasNoErrors();

        // the 400 never left the drawer: all of it is counted, whoever is first
        $this->together([
            [$accountant, 'post', '/expenses/'.\App\Models\Expense::query()->latest('id')->value('id').'/void', ['reason' => 'Mistake', 'money' => 'mistake']],
            [$cashier, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => $drawer]],
        ], ["select id from companies where id = {$this->company->id}"]);

        $this->assertSame('closed', $shift->refresh()->status);
        $this->assertSame([1000.0, 0.0], [$this->ledger('1000'), $this->ledger('5910')]);
    }

    /** @return array<string, array{bool}> */
    public static function whoIsFirst(): array
    {
        return ['the movement first' => [true], 'the closing first' => [false]];
    }

    #[DataProvider('whoIsFirst')]
    public function test_cash_taken_from_a_drawer_to_the_bank_and_the_closing_of_its_shift_are_charged_once(bool $movementFirst): void
    {
        $cashier = $this->till(UserRole::Owner);
        $shift   = CashierShift::withoutGlobalScopes()->where('cashier_id', $cashier->id)->firstOrFail();
        $this->advance($this->patient(), 1000);
        \App\Services\JournalService::post($this->company->id, today(), 'In the safe', [['account' => '1000', 'debit' => 5000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 5000]], null, $shift->branch_id);
        $accountant = $this->signIn(UserRole::Accountant);

        $both = [
            [$accountant, 'post', '/money', ['kind' => 'to_bank', 'amount' => 900, 'moved_on' => today()->toDateString(), 'drawer' => (string) $shift->id]],
            [$cashier, 'post', "/cashier/shifts/{$shift->id}/close", ['counted_cash' => 100]],
        ];
        $this->assertBothSaved($this->together($movementFirst ? $both : array_reverse($both)));

        // 5,000 in the safe and 100 counted, 900 in the bank, and nothing missing
        $this->assertSame('closed', $shift->refresh()->status);
        $this->assertSame([5100.0, 900.0, 0.0], [$this->ledger('1000'), $this->ledger('1010'), $this->ledger('5910')]);
        $this->assertSame([$movementFirst ? 100.0 : 1000.0, $movementFirst ? 0.0 : -900.0], [(float) $shift->expected_cash, (float) $shift->variance]);
    }

    public function test_what_is_owed_to_the_insurance_authority_is_paid_once(): void
    {
        [$a, $b] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Accountant)];
        \App\Services\JournalService::post($this->company->id, today(), 'Payroll', [['account' => '5210', 'debit' => 300, 'credit' => 0], ['account' => '2210', 'debit' => 0, 'credit' => 300]]);
        \App\Services\JournalService::post($this->company->id, today(), 'Capital', [['account' => '1010', 'debit' => 1000, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 1000]]);
        $pay = fn (User $who) => [$who, 'post', '/money', ['kind' => 'insurance', 'amount' => 300, 'place' => 'bank', 'moved_on' => today()->toDateString()]];

        $this->assertOneSaved($this->together([$pay($a), $pay($b)]));
        $this->assertSame([0.0, 700.0, 1], [$this->ledger('2210'), $this->ledger('1010'), \App\Models\MoneyMovement::query()->count()]);
    }

    // ── packages ────────────────────────────────────────────────────────

    public function test_the_last_session_of_a_package_is_given_once(): void
    {
        $a = $this->signIn(UserRole::BranchManager);
        $b = $this->till(UserRole::Owner);
        $package = $this->soldPackage(1);

        $this->assertOneSaved($this->together([[$a, 'post', "/packages/{$package->id}/sessions"], [$b, 'post', "/packages/{$package->id}/sessions"]], ["select id from patient_packages where id = {$package->id}"]));
        $this->assertSame([1, 0.0], [PackageSession::query()->count(), $this->ledger('2300')]);
    }

    public function test_a_session_is_undone_once(): void
    {
        $b = $this->signIn(UserRole::Owner);
        $a = $this->till(UserRole::Owner);
        $package = $this->soldPackage(2);
        $this->form("/packages/{$package->id}/sessions");
        $session = PackageSession::query()->latest('id')->firstOrFail();

        $this->assertOneSaved($this->together([[$a, 'post', "/package-sessions/{$session->id}/void", ['reason' => 'Mistake']], [$b, 'post', "/package-sessions/{$session->id}/void", ['reason' => 'Mistake']]], [$this->organization(), "select id from package_sessions where id = {$session->id}"]));
        $this->assertSame(0, $package->refresh()->sessions_used);
    }

    public function test_an_invoice_is_not_cancelled_while_a_session_of_its_package_is_given(): void
    {
        $this->company->update(['settings' => array_replace($this->company->settings ?? [], ['packages_need_payment' => false])]);
        $a = $this->signIn(UserRole::BranchManager);
        $b = $this->signIn(UserRole::Owner);
        $service = $this->service(300, 'derm');
        $package = Package::create(['company_id' => $this->company->id, 'name' => 'Laser', 'service_id' => $service->id, 'sessions' => 2, 'price' => 600, 'is_active' => true]);
        $this->form('/packages/sell', ['patient_id' => $this->patient()->id, 'package_id' => $package->id]);
        $invoice = Invoice::query()->latest('id')->firstOrFail();
        $this->form("/invoices/{$invoice->id}/issue");
        $pp = PatientPackage::query()->where('invoice_id', $invoice->id)->firstOrFail();

        $answers = $this->together([[$a, 'post', "/packages/{$pp->id}/sessions"], [$b, 'post', "/invoices/{$invoice->id}/cancel", ['reason' => 'Mistake']]]);

        $this->assertOneSaved($answers);
    }

    // ── insurers ────────────────────────────────────────────────────────

    public function test_a_claim_is_paid_once(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Accountant), $this->signIn(UserRole::Owner)];
        $claim = $this->approvedClaim(500);

        $this->assertOneSaved($this->together([[$a, 'post', "/claims/{$claim->id}/pay", ['method' => 'transfer']], [$b, 'post', "/claims/{$claim->id}/pay", ['method' => 'transfer']]], ["select id from claims where id = {$claim->id}"]));
        $this->assertSame([400.0, 1], [(float) $claim->refresh()->paid_amount, ClaimPayment::query()->count()]);
    }

    public function test_a_claim_payment_is_voided_once(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Accountant), $this->signIn(UserRole::Owner)];
        $claim = $this->approvedClaim(500);
        $this->form("/claims/{$claim->id}/pay", ['method' => 'transfer', 'gross' => 100]);
        $payment = ClaimPayment::query()->latest('id')->firstOrFail();
        $this->form("/claims/{$claim->id}/pay", ['method' => 'transfer', 'gross' => 300]);

        $answers = $this->together([[$a, 'post', "/claim-payments/{$payment->id}/void", ['reason' => 'Mistake']], [$b, 'post', "/claim-payments/{$payment->id}/void", ['reason' => 'Mistake']]], [$this->organization(), "select id from claim_payments where id = {$payment->id}"]);

        $this->assertSame(300.0, (float) $claim->refresh()->paid_amount);
        $this->assertOneSaved($answers);
    }

    public function test_an_invoice_does_not_enter_two_new_claims(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Accountant), $this->signIn(UserRole::Owner)];
        $contract = $this->insurer();
        $invoice = $this->insuredInvoice($contract, [[$this->service(500)]]);
        $form = ['insurer_id' => $contract->insurer_id, 'invoice_ids' => [$invoice->id]];

        $this->assertOneSaved($this->together([[$a, 'post', '/claims', $form], [$b, 'post', '/claims', $form]]));
    }

    public function test_an_invoice_added_to_two_draft_claims_enters_one(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Accountant), $this->signIn(UserRole::Owner)];
        $contract = $this->insurer();
        $claims = [];
        foreach ([1, 2] as $n) {
            $this->form('/claims', ['insurer_id' => $contract->insurer_id, 'invoice_ids' => [$this->insuredInvoice($contract, [[$this->service(500)]])->id]]);
            $claims[] = Claim::query()->latest('id')->firstOrFail();
        }
        $invoice = $this->insuredInvoice($contract, [[$this->service(700)]]);
        $form = ['invoice_ids' => [$invoice->id]];

        $answers = $this->together([[$a, 'post', "/claims/{$claims[0]->id}/add", $form], [$b, 'post', "/claims/{$claims[1]->id}/add", $form]], [$this->organization(), "select id from invoices where id = {$invoice->id}"]);

        $this->assertSame(1, DB::table('claim_invoices')->where('invoice_id', $invoice->id)->where('state', 'open')->count(), 'The invoice of 700 is claimed once.');
        $this->assertOneSaved($answers);
    }

    public function test_an_invoice_is_not_cancelled_while_it_enters_a_claim(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Owner), $this->signIn(UserRole::Owner)];
        $contract = $this->insurer();
        $invoice = $this->insuredInvoice($contract, [[$this->service(500)]]);

        $answers = $this->together([[$a, 'post', '/claims', ['insurer_id' => $contract->insurer_id, 'invoice_ids' => [$invoice->id]]], [$b, 'post', "/invoices/{$invoice->id}/cancel", ['reason' => 'Mistake']]], [$this->organization(), "select id from invoices where id = {$invoice->id}"]);

        $this->assertSame('issued', $invoice->refresh()->status, 'The claim came first: '.json_encode($answers));
        $this->assertOneSaved($answers);
    }

    // ── suppliers, commissions, salaries, assets ────────────────────────

    public function test_a_supplier_bill_is_paid_once(): void
    {
        $b = $this->signIn(UserRole::Accountant);
        $a = $this->till(UserRole::Owner);
        $this->advance($this->patient(), 1000);
        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'Alpha']);
        $this->form('/bills', ['supplier_id' => $supplier->id, 'bill_date' => '2026-11-02', 'lines' => [['category_id' => $this->category()->id, 'description' => 'Gloves', 'amount' => 200]]]);
        $bill = SupplierBill::query()->latest('id')->firstOrFail();
        $form = ['amount' => 200, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'];

        $this->assertOneSaved($this->together([[$a, 'post', "/bills/{$bill->id}/pay", $form], [$b, 'post', "/bills/{$bill->id}/pay", $form]]));
        $this->assertSame(1, SupplierPayment::query()->count());
    }

    public function test_commissions_are_run_once_and_paid_once(): void
    {
        $b = $this->signIn(UserRole::Accountant);
        $doctor = $this->doctor();
        $this->terms($doctor);
        $a = $this->ownerWithShift();
        $this->collect($this->doctorsInvoice($doctor, [[$this->service(1000)]]), 1000);

        $answers = $this->together([[$a, 'post', '/doctors/run'], [$b, 'post', '/doctors/run']]);
        $this->assertNoCrash($answers);
        $this->assertSame([400.0, 1], [(float) CommissionStatement::query()->sum('total'), CommissionStatement::query()->count()]);

        $form = ['amount' => 400, 'paid_from' => 'cash', 'paid_on' => '2026-11-02'];
        $this->assertOneSaved($this->together([[$a, 'post', "/doctors/{$doctor->id}/pay", $form], [$b, 'post', "/doctors/{$doctor->id}/pay", $form]]));
        $this->assertSame(1, DoctorPayment::query()->count());

        // he owes 100 after a correction, and two people record that he gave it back
        CommissionStatement::query()->sole()->update(['total' => 300]);
        $form = ['amount' => 100, 'received_in' => 'cash', 'received_on' => '2026-11-02'];
        $this->assertOneSaved($this->together([[$a, 'post', "/doctors/{$doctor->id}/receive", $form], [$b, 'post', "/doctors/{$doctor->id}/receive", $form]]));
        $this->assertSame([400.0, -100.0], DoctorPayment::query()->orderBy('id')->get()->pluck('amount')->all());
    }

    public function test_a_payroll_month_is_prepared_posted_and_paid_once(): void
    {
        $b = $this->signIn(UserRole::Accountant);
        $a = $this->till(UserRole::Owner);
        $this->advance($this->patient(), 50000);
        Employee::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'seq' => 1, 'code' => 'EMP-0001', 'name' => 'Sara', 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 9000, 'status' => 'active']);

        $this->assertOneSaved($this->together([[$a, 'post', '/payroll', ['month' => '2026-10']], [$b, 'post', '/payroll', ['month' => '2026-10']]]));
        $run = PayrollRun::query()->sole();
        $this->assertOneSaved($this->together([[$a, 'post', "/payroll/{$run->id}/post"], [$b, 'post', "/payroll/{$run->id}/post"]]));
        $this->assertSame(-9000.0, $this->ledger('2200'));
        $form = ['paid_from' => 'cash', 'paid_on' => '2026-11-02'];
        $this->assertOneSaved($this->together([[$a, 'post', "/payroll/{$run->id}/pay", $form], [$b, 'post', "/payroll/{$run->id}/pay", $form]]));
        $this->assertSame([0.0, 1], [$this->ledger('2200'), PayrollPayment::query()->count()]);
    }

    public function test_depreciation_of_a_month_is_run_once(): void
    {
        [$b, $a] = [$this->signIn(UserRole::Accountant), $this->signIn(UserRole::Owner)];
        $this->form('/assets', ['name' => 'Laser', 'category' => 'medical', 'purchase_date' => '2026-09-01', 'cost' => 12000, 'source' => 'purchase', 'life_years' => 1, 'start_month' => '2026-10', 'paid_from' => 'owner', 'funding' => 'paid']);

        $this->assertOneSaved($this->together([[$a, 'post', '/assets/depreciation', ['month' => '2026-10']], [$b, 'post', '/assets/depreciation', ['month' => '2026-10']]]));
        $this->assertSame([-1000.0, 1], [$this->ledger('1390'), DepreciationRun::query()->count()]);
    }

    /** @return array<string, array{0: string}> */
    public static function lateEntries(): array
    {
        return ['an invoice' => ['invoice'], 'an adjustment' => ['adjustment'], 'a session' => ['session']];
    }

    #[DataProvider('lateEntries')]
    public function test_nothing_is_posted_in_a_month_that_was_just_closed(string $kind): void
    {
        $auditor = $this->signIn(UserRole::Auditor);
        $a = $this->till(UserRole::Owner);
        Carbon::setTestNow('2026-10-20 10:00:00');
        $request = match ($kind) {
            'invoice' => (function () use ($a) {
                $this->form('/invoices', ['patient_id' => $this->patient()->id]);
                $invoice = Invoice::query()->latest('id')->firstOrFail();
                $this->putJson("/invoices/{$invoice->id}", ['lines' => [['service_id' => $this->service(300)->id, 'quantity' => 1]], 'discount_type' => 'percent', 'discount_value' => 0])->assertOk();

                return [$a, 'post', "/invoices/{$invoice->id}/issue"];
            })(),
            'adjustment' => [$a, 'post', "/auditor/closing/adjustments/{$this->pendingAdjustment('2026-10-20')->id}/approve"],
            'session'    => [$a, 'post', "/packages/{$this->soldPackage(2)->id}/sessions", ['performed_on' => '2026-10-20']],
        };
        Carbon::setTestNow('2026-11-02 10:00:00');
        $before = JournalEntry::query()->count();

        // the closing goes first; the entry has already begun and waits behind it
        $answers = $this->together([[$auditor, 'post', '/month-end/close', ['month' => '2026-10', 'acknowledge' => true]], $request]);

        $this->assertNoCrash($answers);
        $this->assertTrue($this->saved($answers[0]), (string) $answers[0]['message']);
        $this->assertSame($before, JournalEntry::query()->count(), 'An entry of October was posted after October was closed.');
        $this->assertOneSaved($answers);
    }
}
