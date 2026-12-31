<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ExpenseCategory;
use App\Models\Package;
use App\Models\Supplier;
use App\Models\User;
use App\Services\BooksCheck;
use App\Services\ExpenseDrawer;
use App\Services\MoneyService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\Concerns\MakesCommissions;
use Tests\TestCase;

/**
 * Hundreds of money operations in a random order, through the real addresses, in a clinic with two branches. The order comes from a seed,
 * so a run can be repeated. After every one of them the books must agree: the app's own checks (BooksCheck), and a second set worked out
 * here from the raw journal lines and the documents. A failure prints the seed and everything done so far.
 *
 * To follow one seed further: RANDOM_SEED=7 RANDOM_STEPS=1000 vendor/bin/phpunit … --filter Random
 */
class RandomOperationsTest extends TestCase
{
    use BillsPatients, FillsBranches, MakesCommissions, RefreshDatabase;

    private const STEPS = 400;

    private Randomizer $dice;

    private int $number;

    /** @var array<int, string> */
    private array $done = [];

    /** @var array<string, array{ok: int, refused: int}> */
    private array $tally = [];

    /** @var array<string, int> how often each one went through, over all the seeds */
    private static array $worked = [];

    /** @var array<int, User> the branch's cashier with an open shift, by branch */
    private array $tills = [];

    private User $boss;

    private array $stock = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBranches();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    /** @return array<string, array{0: int}> */
    public static function seeds(): array
    {
        $seeds = getenv('RANDOM_SEED') ? [(int) getenv('RANDOM_SEED')] : [1, 2, 3];

        return collect($seeds)->mapWithKeys(fn ($s) => ["seed {$s}" => [$s]])->all();
    }

    #[DataProvider('seeds')]
    public function test_the_books_agree_after_every_operation(int $seed): void
    {
        $this->play($seed, (int) (getenv('RANDOM_STEPS') ?: self::STEPS));
        foreach ($this->operations() as $name => $x) {
            self::$worked[$name] = (self::$worked[$name] ?? 0) + ($this->tally[$name]['ok'] ?? 0);
        }
    }

    /** A clinic, and this many operations in it; $until stops as soon as every operation went through once. */
    private function play(int $seed, int $steps, bool $until = false): void
    {
        $this->number = $seed;
        $this->dice = new Randomizer(new Mt19937($seed));
        $this->stage();
        $this->check();

        $bag = [];
        foreach ($this->operations() as $name => [$weight]) {
            $bag = array_merge($bag, array_fill(0, $weight, $name));
        }
        for ($step = 0; $step < $steps; $step++) {
            if ($until && $this->missing() === []) {
                return;
            }
            Carbon::setTestNow(now()->addMinutes($this->dice->getInt(10, 60 * 9)));
            // every second step tries something this run has not managed yet
            $rest = $step % 2 === 1 ? array_values(array_filter(array_keys($this->operations()), fn ($n) => ! ($this->tally[$n]['ok'] ?? 0) && ! ($until && (self::$worked[$n] ?? 0)))) : [];
            $rest = $this->dice->shuffleArray($rest);
            $this->operateOne($rest) || $this->operate($this->pick($bag));
        }
    }

    /** @return array<int, string> the operations that never went through, in this run or in the ones before it */
    private function missing(): array
    {
        return array_values(array_filter(array_keys($this->operations()), fn ($n) => (self::$worked[$n] ?? 0) + ($this->tally[$n]['ok'] ?? 0) === 0));
    }

    /** An operation that was always refused was never tested. Runs after the seeds, and plays on in one more clinic for what they missed. */
    public function test_every_operation_went_through_at_least_once(): void
    {
        if (self::$worked === [] || getenv('RANDOM_SEED')) {
            $this->markTestSkipped('This one looks at what the three seeds did; run the whole file.');
        }
        if ($this->operations() && $this->missing() !== []) {
            $this->play(4, 900, true);
        }
        $this->assertSame([], $this->missing(), 'These were refused every time.');
    }

    /** The control: money moved to the other branch behind the back of the app is noticed by the second set of checks, not by the app's own. */
    public function test_control_an_entry_in_the_wrong_branch_is_noticed(): void
    {
        $this->number = 1;
        $this->dice = new Randomizer(new Mt19937(1));
        $this->stage();
        $this->actingAs($this->tills[$this->maadi->id]);
        Cache::flush();
        $this->post('/patients/'.$this->patients[$this->maadi->id][0]->id.'/advances', ['method' => 'cash', 'amount' => 100])->assertSessionHasNoErrors();
        $this->check();
        DB::table('journal_entries')->orderByDesc('id')->limit(1)->update(['branch_id' => $this->helio->id]);
        $this->assertTrue(BooksCheck::run($this->company->id)['all_ok']);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessage('The documents and the books do not agree.');
        $this->check();
    }

    /** Found by the random run: the check of the VAT account forgets the VAT given back with a cancelled package. */
    #[DataProvider('packagesToCancel')]
    public function test_the_vat_check_agrees_after_a_package_is_cancelled(bool $taxable): void
    {
        $this->signIn(UserRole::Owner, ['branch_id' => $this->maadi->id]);
        $this->openShift();
        $package = Package::create(['company_id' => $this->company->id, 'name' => 'Laser', 'service_id' => $this->service(1000, 'derm', $taxable)->id, 'sessions' => 2, 'price' => 2000, 'is_active' => true]);
        $this->post('/packages/sell', ['patient_id' => $this->patient(['branch_id' => $this->maadi->id])->id, 'package_id' => $package->id])->assertSessionHasNoErrors();
        $invoice = \App\Models\Invoice::query()->latest('id')->firstOrFail();
        $this->post("/invoices/{$invoice->id}/issue")->assertSessionHasNoErrors();
        $this->collect($invoice->refresh(), $invoice->due());
        $this->post('/packages/'.DB::table('patient_packages')->value('id').'/cancel', ['reason' => 'Travels'])->assertSessionHasNoErrors();

        $this->assertSame(0.0, $this->ledger('2100'), 'All the VAT was given back with the package.');
        $this->assertSame([], array_values(array_filter(BooksCheck::run($this->company->id)['checks'], fn ($c) => ! $c['ok'])));
    }

    /** @return array<string, array{0: bool}> */
    public static function packagesToCancel(): array
    {
        return ['without VAT (control)' => [false], 'with VAT' => [true]];
    }

    /** Found by the random run: a receipt is voided after its money was already given back with a credit note, so the money goes back twice. */
    #[DataProvider('settlements')]
    public function test_a_receipt_whose_money_was_given_back_is_not_voided(?string $settlement): void
    {
        $this->signIn(UserRole::Owner, ['branch_id' => $this->maadi->id]);
        $this->openShift();
        $this->post('/patients/'.$this->patient()->id.'/advances', ['method' => 'cash', 'amount' => 1000])->assertSessionHasNoErrors();
        $invoice = $this->issuedInvoice([[$this->service(300)]]);
        $this->collect($invoice, 300);
        $payment = (int) DB::table('payments')->where('invoice_id', $invoice->id)->value('id');
        if ($settlement) {
            $this->post("/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->value('id'), 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => $settlement])->assertSessionHasNoErrors();
        }

        Cache::flush();
        $this->post("/payments/{$payment}/void", ['reason' => 'Mistake']);

        $this->assertSame($settlement ? 'posted' : 'voided', DB::table('payments')->where('id', $payment)->value('status'));
        $this->assertSame([], array_values(array_filter(BooksCheck::run($this->company->id)['checks'], fn ($c) => ! $c['ok'])));
    }

    /** @return array<string, array{0: ?string}> */
    public static function settlements(): array
    {
        return ['nothing given back (control)' => [null], 'given back in cash' => ['cash'], 'kept as his credit' => ['credit']];
    }

    /** Undoing a receipt takes money out of the drawer or the bank, and neither may go below zero. */
    #[DataProvider('spending')]
    public function test_a_receipt_whose_money_was_spent_is_not_voided(string $what, float $spent): void
    {
        $this->signIn(UserRole::Owner, ['branch_id' => $this->maadi->id]);
        $this->openShift();
        $category = ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->company->id, 'name' => 'Rent'], ['account_code' => '5300'])->id;
        if ($what === 'insurer') {
            $contract = $this->insurer('MedNet', 0);
            $invoice = $this->insuredInvoice($contract, [[$this->service(100)]]);
            $this->post('/claims', ['insurer_id' => $contract->insurer_id, 'invoice_ids' => [$invoice->id]])->assertSessionHasNoErrors();
            $claim = DB::table('claims')->value('id');
            $this->post("/claims/{$claim}/submit")->assertSessionHasNoErrors();
            $this->post("/claims/{$claim}/respond", ['answers' => [['claim_invoice_id' => DB::table('claim_invoices')->value('id'), 'approved' => 100]]])->assertSessionHasNoErrors();
            $this->post("/claims/{$claim}/pay", ['method' => 'transfer'])->assertSessionHasNoErrors();
            $undo = '/claim-payments/'.DB::table('claim_payments')->value('id').'/void';
        } else {
            $this->post('/patients/'.$this->patient()->id.'/advances', ['method' => $what === 'cash' ? 'cash' : 'card', 'amount' => 100])->assertSessionHasNoErrors();
            $undo = '/payments/'.DB::table('payments')->value('id').'/void';
        }
        if ($spent) {
            $this->post('/expenses', ['expense_date' => now()->toDateString(), 'category_id' => $category, 'description' => 'Rent', 'net' => $spent, 'paid_from' => $what === 'cash' ? 'cash' : 'bank', 'drawer' => 'safe', 'branch_id' => $this->maadi->id])->assertSessionHasNoErrors();
        }

        Cache::flush();
        $this->post($undo, ['reason' => 'Mistake']);

        $came = $what === 'insurer' ? 99.0 : 100.0;      // the insurer keeps 1% withholding tax
        $this->assertSame($spent ? $came - $spent : 0.0, $this->ledger($what === 'cash' ? '1000' : '1010'), 'What is left after the expense stays; it never goes below zero.');
    }

    /** @return array<string, array{0: string, 1: float}> */
    public static function spending(): array
    {
        return ['cash, not spent (control)' => ['cash', 0], 'card, not spent (control)' => ['bank', 0], 'insurer, not spent (control)' => ['insurer', 0], 'cash' => ['cash', 80], 'card' => ['bank', 80], 'insurer' => ['insurer', 80]];
    }

    // ── one operation ───────────────────────────────────────────────────

    /** The first of these that has something to work on. */
    private function operateOne(array $names): bool
    {
        foreach ($names as $name) {
            if ($this->operate($name)) {
                return true;
            }
        }

        return false;
    }

    /** False when there is nothing to do it with yet. */
    private function operate(string $name): bool
    {
        $request = ($this->operations()[$name][1])();
        if (! $request) {
            return false;
        }
        [$who, $url, $body, $verb] = $request + [2 => [], 3 => 'POST'];

        Cache::flush();
        session()->forget(['errors', 'error', 'success']);
        $before  = $this->totals();
        $answer  = $this->actingAs($who->fresh())->call($verb, $url, $body);
        $errors  = session('errors')?->getBag('default')->all() ?? [];
        $refused = $errors[0] ?? session('error') ?? ($answer->getStatusCode() >= 400 ? $answer->getStatusCode().' '.$answer->exception?->getMessage() : null);

        $this->done[] = count($this->done) + 1 .'. '.now()->format('m-d H:i')." {$name}: {$verb} {$url} ".json_encode($body).' by '.($who->branch_id ? "branch {$who->branch_id}" : 'the owner').' → '.($refused ? "refused: {$refused}" : 'ok');
        $this->tally[$name] ??= ['ok' => 0, 'refused' => 0];
        $this->tally[$name][$refused ? 'refused' : 'ok']++;

        if ($answer->getStatusCode() >= 500) {
            $this->fail('An error page: '.$answer->exception?->getMessage().' '.$this->story());
        }
        if ($refused) {
            $this->assertSame($before, $this->totals(), 'A refused operation changed the books. '.$this->story());
        }
        $this->check();

        return true;
    }

    private function totals(): array
    {
        return [DB::table('journal_entries')->count(), (string) DB::table('journal_lines')->sum('debit'), DB::table('payments')->count(), (string) DB::table('invoices')->sum('paid_amount')];
    }

    private function story(): string
    {
        return "\nseed {$this->number}, ".count($this->done)." operations:\n".implode("\n", array_slice($this->done, -80))."\n";
    }

    // ── the dice ────────────────────────────────────────────────────────

    private function pick(array $from): mixed
    {
        return $from ? array_values($from)[$this->dice->getInt(0, count($from) - 1)] : null;
    }

    private function chance(int $percent): bool
    {
        return $this->dice->getInt(1, 100) <= $percent;
    }

    /** A sum of money up to this much, sometimes with piastres, sometimes all of it, now and then too much. */
    private function money(float $max): float
    {
        return match (true) {
            $max < 1            => $max,
            $this->chance(40)   => round($max, 2),
            $this->chance(5)    => round($max + 1, 2),
            default             => round($this->dice->getInt(100, (int) floor($max * 100)) / 100, 2),
        };
    }

    /** A random row of a table of this clinic. */
    private function one(string $table, string $where = '1 = 1'): ?object
    {
        return $this->pick(DB::table($table)->where('company_id', $this->company->id)->whereRaw($where)->orderByDesc('id')->limit(25)->get()->all());
    }

    private function till(?int $branch = null): User
    {
        return $branch ? $this->tills[$branch] : $this->pick($this->tills);
    }

    // ── the clinic ──────────────────────────────────────────────────────

    private function stage(): void
    {
        $this->company->update(['settings' => array_replace($this->company->settings ?? [], ['refund_limit_staff' => 100000, 'discount_limit_manager' => 100, 'packages_need_payment' => $this->chance(50), 'payroll_insurance_employee' => 11, 'payroll_insurance_employer' => 18.75])]);
        $this->boss = $this->makeUser(UserRole::Owner, $this->company, ['name' => 'Boss']);
        $this->actingAs($this->boss)->post('/opening-balances', ['as_of' => '2026-11-01', 'cash' => [['branch_id' => $this->maadi->id, 'amount' => 6000], ['branch_id' => $this->helio->id, 'amount' => 6000]], 'bank' => 9000])->assertSessionHasNoErrors()->assertRedirect();
        foreach ([$this->maadi, $this->helio] as $branch) {
            $this->tills[$branch->id] = $till = $this->pinned(UserRole::Owner, $branch, ['name' => "Till of {$branch->name}"]);
            $this->actingAs($till);
            $this->openShift(500);
            $this->patients[$branch->id] = [];
            foreach (range(1, 4) as $i) {
                $this->patients[$branch->id][] = $this->patient(['branch_id' => $branch->id]);
            }
        }
        $id = $this->company->id;
        $this->stock['services'] = [$this->service(300), $this->service(249.99, 'proc'), $this->service(1250.5, 'derm', true), $this->service(175.25, 'dent', true), $this->service(90, 'lab')];
        $this->stock['packages'] = [
            Package::create(['company_id' => $id, 'name' => 'Laser', 'service_id' => $this->stock['services'][2]->id, 'sessions' => 3, 'price' => 1000, 'is_active' => true, 'validity_days' => 20]),
            Package::create(['company_id' => $id, 'name' => 'Peel', 'service_id' => $this->stock['services'][1]->id, 'sessions' => 2, 'price' => 450, 'is_active' => true, 'validity_days' => 4]),
            Package::create(['company_id' => $id, 'name' => 'Physio', 'service_id' => $this->stock['services'][1]->id, 'sessions' => 4, 'price' => 799.99, 'is_active' => true]),
        ];
        foreach ([$this->insurer('MedNet', 20), $this->insurer('AXA', 0)] as $contract) {
            foreach ($this->tills as $branch => $till) {
                $p = $this->insuredPatient($contract);
                $p->update(['branch_id' => $branch]);
                $this->patients[$branch][] = $p;
            }
            $this->stock['insurers'][] = $contract->insurer_id;
        }
        foreach (['Dr. One', 'Dr. Two'] as $name) {
            $this->stock['doctors'][] = $d = $this->doctor($name);
            $this->terms($d);
        }
        // bills that the insurers owe from the first day: a claim needs one, and few come up by chance
        foreach ($this->tills as $branch => $till) {
            foreach (array_slice($this->patients[$branch], -2) as $p) {
                foreach (range(1, 2) as $i) {
                    Cache::flush();
                    $this->actingAs($till);
                    $this->issuedInvoice([[$this->stock['services'][$i]]], [], $p);
                }
            }
        }
        $this->stock['supplier']   = Supplier::create(['company_id' => $id, 'name' => 'Alpha']);
        $this->stock['categories'] = [ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['company_id' => $id, 'name' => 'Rent'], ['account_code' => '5300'])->id, ExpenseCategory::withoutGlobalScopes()->firstOrCreate(['company_id' => $id, 'name' => 'Repairs'], ['account_code' => '5330'])->id];
        foreach ([$this->maadi, $this->helio] as $i => $branch) {
            $nurse = $this->row(\App\Models\Employee::class, ['branch_id' => $branch->id, 'name' => "Nurse {$i}", 'job_title' => 'Nurse', 'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 1500 + $i * 333, 'status' => 'active', 'insured' => true, 'monthly_income_tax' => 60]);
            \App\Models\EmployeePayItem::create(['company_id' => $id, 'employee_id' => $nurse->id, 'kind' => 'deduction', 'name' => 'Fund', 'amount' => 25, 'sort' => 1]);
        }
        $this->stageRareDebts();
    }

    /** Two that need a few steps in a row: a doctor who was paid before a refund (he owes 120), and a shared asset bought on credit. */
    private function stageRareDebts(): void
    {
        $doctor = $this->stock['doctors'][0];
        $till   = $this->tills[$this->maadi->id];
        $send   = function (User $by, string $to, array $form = []) {
            Cache::flush();
            $this->actingAs($by)->post($to, $form)->assertSessionHasNoErrors();
        };
        Cache::flush();
        $this->actingAs($till);
        $invoice = $this->doctorsInvoice($doctor, [[$this->stock['services'][0]]], [], $this->patients[$this->maadi->id][0]);
        $this->collect($invoice, 300);
        $send($this->boss, '/doctors/run');
        $send($this->boss, "/doctors/{$doctor->id}/pay", ['amount' => 120, 'paid_from' => 'bank', 'paid_on' => now()->toDateString()]);
        $send($till, "/invoices/{$invoice->id}/credit-notes", ['lines' => [['invoice_line_id' => $invoice->lines()->value('id'), 'quantity' => 1]], 'reason' => 'Not given', 'settlement' => 'cash']);
        $send($this->boss, '/doctors/run');
        $send($this->boss, '/assets', ['name' => 'Server', 'category' => 'medical', 'branch_id' => null, 'purchase_date' => now()->toDateString(), 'cost' => 1500, 'salvage_value' => 0, 'source' => 'purchase', 'life_years' => 1, 'start_month' => now()->format('Y-m'),
            'funding' => 'credit', 'down_payment' => 0, 'supplier_id' => $this->stock['supplier']->id, 'plan' => [['mode' => 'amount', 'value' => 1500, 'due_date' => now()->addMonth()->toDateString()]]]);
    }

    /** @var array<int, array> */
    private array $patients = [];

    /**
     * What can happen: name => [how often, what to send]. A request is [who, address, form, verb]; null when there is nothing to do it with.
     * Records are picked without looking at what is allowed, so many of them are refused: that is part of the test.
     *
     * @return array<string, array{0: int, 1: callable}>
     */
    private function operations(): array
    {
        $why   = ['reason' => 'Mistake'];
        $from  = fn () => $this->chance(60) ? 'cash' : 'bank';
        $today = fn () => now()->toDateString();
        $mine  = fn (?object $r, callable $f) => $r ? $f($r, isset($r->branch_id) ? $this->tills[$r->branch_id] : $this->till()) : null;
        $month = fn () => now()->subMonth()->format('Y-m');

        return [
            // invoices
            'write a draft' => [18, function () {
                $till = $this->till();

                return [$till, '/invoices', ['patient_id' => $this->pick($this->patients[$till->branch_id])->id]];
            }],
            'fill a draft' => [26, fn () => $mine($this->one('invoices', "status = 'draft'"), function ($i, $till) {
                $lines = [];
                foreach (range(1, $this->dice->getInt(1, 3)) as $n) {
                    $lines[] = ['service_id' => $this->pick($this->stock['services'])->id, 'quantity' => $this->dice->getInt(1, 3)];
                }
                $discount = $this->chance(35);
                $percent  = $this->chance(50);
                DB::table('invoices')->where('id', $i->id)->update(['doctor_id' => $this->pick($this->stock['doctors'])->id]);

                return [$till, "/invoices/{$i->id}", ['lines' => $lines, 'discount_type' => $percent ? 'percent' : 'amount', 'discount_value' => $discount ? ($percent ? $this->pick([5, 12.5, 33.33]) : 47.35) : 0, 'discount_reason' => 'Offer'], 'PUT'];
            })],
            'issue' => [26, fn () => $mine($this->one('invoices', "status = 'draft'"), fn ($i, $till) => [$till, "/invoices/{$i->id}/issue"])],
            'back to draft' => [4, fn () => $mine($this->one('invoices', "status = 'issued'"), fn ($i, $till) => [$till, "/invoices/{$i->id}/draft"])],
            'cancel an invoice' => [4, fn () => $mine($this->one('invoices', "status <> 'cancelled'"), fn ($i, $till) => [$till, "/invoices/{$i->id}/cancel", $why])],

            // money of patients
            'collect' => [34, fn () => $mine($this->one('invoices', "status = 'issued' and patient_share > paid_amount + credited_amount"), function ($i, $till) {
                $due = round($i->patient_share - $i->paid_amount - $i->credited_amount, 2);
                $credit = $this->chance(20) ? $this->money($due) : 0;
                $rest = round(max(0, $due - $credit), 2);

                return [$till, "/invoices/{$i->id}/payments", $credit ? ['credit_amount' => $credit] + ($rest ? ['method' => 'cash', 'amount' => $rest] : []) : ['method' => $this->pick(['cash', 'cash', 'card', 'transfer']), 'amount' => $this->money($due)]];
            })],
            'take an advance' => [16, function () {
                $till = $this->till();

                return [$till, '/patients/'.$this->pick($this->patients[$till->branch_id])->id.'/advances', ['method' => $this->pick(['cash', 'card']), 'amount' => $this->money(900)]];
            }],
            'use a credit' => [8, fn () => $mine($this->one('invoices', "status = 'issued' and patient_share > paid_amount + credited_amount and patient_id in (select patient_id from payments where type = 'advance' and status = 'posted')"),
                fn ($i, $till) => [$till, "/invoices/{$i->id}/payments", ['credit_amount' => $this->money(min(100, $i->patient_share - $i->paid_amount - $i->credited_amount))]])],
            'give a credit back' => [10, fn () => $mine($this->one('payments', "type = 'advance' and status = 'posted'"), fn ($p, $till) => [$till, "/patients/{$p->patient_id}/credit-refunds", ['method' => $this->pick(['cash', 'transfer']), 'amount' => $this->money((float) $p->amount)]])],
            'void a receipt' => [7, fn () => $mine($this->one('payments', "status = 'posted'"), fn ($p, $till) => [$till, "/payments/{$p->id}/void", $why])],
            'credit note' => [9, fn () => $mine($this->one('invoices', "status = 'issued'"), function ($i, $till) {
                $line = $this->pick(DB::table('invoice_lines')->where('invoice_id', $i->id)->orderBy('id')->get()->all());

                return $line ? [$till, "/invoices/{$i->id}/credit-notes", ['lines' => [['invoice_line_id' => $line->id, 'quantity' => $this->dice->getInt(1, $line->quantity)]], 'reason' => 'Not given', 'settlement' => $this->pick(['cash', 'bank', 'credit'])]] : null;
            })],
            'close a shift' => [3, function () {
                $s = $this->one('cashier_shifts', "status = 'open'");

                return $s ? [$this->till($s->branch_id), "/cashier/shifts/{$s->id}/close", ['counted_cash' => max(0, round(PaymentService::totals(\App\Models\CashierShift::withoutGlobalScopes()->find($s->id))['expected'] + $this->pick([0, 0, -12.25, 5]), 2)), 'notes' => 'Counted']] : null;
            }],
            'open a shift' => [9, fn () => [$this->till(), '/cashier/shifts', ['opening_float' => $this->pick([0, 200, 500])]]],

            // packages
            'sell a package' => [8, function () {
                $till = $this->till();

                return [$till, '/packages/sell', ['patient_id' => $this->pick($this->patients[$till->branch_id])->id, 'package_id' => $this->pick($this->stock['packages'])->id, 'quantity' => $this->dice->getInt(1, 2)]];
            }],
            'give a session' => [18, fn () => $mine(($this->chance(70) ? $this->one('patient_packages', "status = 'active' and (expires_on is null or expires_on >= '{$today()}') and invoice_id in (select id from invoices where paid_amount >= patient_share - 0.004)") : null) ?? $this->one('patient_packages', "status = 'active'"), fn ($p, $till) => [$till, "/packages/{$p->id}/sessions", ['performed_on' => $today(), 'doctor_id' => $this->pick($this->stock['doctors'])->id]])],
            'undo a session' => [8, fn () => ($s = $this->one('package_sessions', "status = 'given'")) ? [$this->tills[DB::table('patient_packages')->where('id', $s->patient_package_id)->value('branch_id')], "/package-sessions/{$s->id}/void", $why] : null],
            'cancel a package' => [5, fn () => $mine($this->one('patient_packages'), fn ($p, $till) => [$till, "/packages/{$p->id}/cancel", $why])],
            'expire a package' => [8, fn () => $mine($this->one('patient_packages', "status = 'active' and expires_on < '{$today()}'"), fn ($p, $till) => [$till, "/packages/{$p->id}/expire"])],

            // insurers
            'make a claim' => [8, function () {
                $insurer = $this->pick($this->stock['insurers']);
                $ids = DB::table('invoices')->where('insurer_id', $insurer)->where('status', 'issued')->where('insurer_share', '>', 0)->orderByDesc('id')->limit(6)->pluck('id')->filter(fn () => $this->chance(60))->values()->all();

                return $ids ? [$this->boss, '/claims', ['insurer_id' => $insurer, 'invoice_ids' => $ids]] : null;
            }],
            'send a claim' => [12, fn () => ($c = $this->one('claims', "status = 'draft'")) ? [$this->boss, "/claims/{$c->id}/submit"] : null],
            'the insurer answers' => [12, function () {
                $c   = $this->one('claims', "status in ('submitted', 'pending')");
                $all = $this->chance(30) || ! ($this->tally['take an invoice out of a claim']['ok'] ?? 0);                 // the whole claim refused: the only kind that can be sent again

                return $c ? [$this->boss, "/claims/{$c->id}/respond", ['answers' => DB::table('claim_invoices')->where('claim_id', $c->id)->where('state', 'open')->orderBy('id')->get()
                    ->map(fn ($l) => ['claim_invoice_id' => $l->id, 'approved' => $all ? 0 : $this->pick([(float) $l->claimed, (float) $l->claimed, round($l->claimed * 0.73, 2), 0]), 'reason' => 'Contract price'])->all()]] : null;
            }],
            'the insurer pays' => [14, fn () => ($c = $this->one('claims', "status in ('approved', 'submitted')")) ? [$this->boss, "/claims/{$c->id}/pay", ['method' => 'transfer', 'gross' => $this->money(max(1, $c->approved_amount - $c->paid_amount)), 'withheld' => $this->pick([0, 0.75]), 'received_on' => $today()]] : null],
            'send a claim again' => [8, fn () => ($c = $this->one('claims', $this->chance(80) ? "status = 'rejected'" : "status in ('rejected', 'approved')")) ? [$this->boss, "/claims/{$c->id}/resubmit"] : null],
            'take an invoice out of a claim' => [8, fn () => ($l = ($this->chance(70) ? $this->one('claim_invoices', "state = 'open' and approved = 0 and paid = 0 and written_off = 0") : null) ?? ($this->chance(20) ? $this->one('claim_invoices', "state = 'open'") : null)) ? [$this->boss, "/claims/{$l->claim_id}/release", ['claim_invoice_id' => $l->id]] : null],
            'write off a claim' => [8, fn () => ($l = $this->one('claim_invoices', "state = 'open' and approved is not null")) ? [$this->boss, "/claims/{$l->claim_id}/writeoff", ['claim_invoice_id' => $l->id, 'amount' => $this->money(max(1, $l->claimed - $l->paid - $l->written_off)), 'reason' => 'Refused']] : null],
            'void a claim payment' => [3, fn () => ($p = $this->one('claim_payments')) ? [$this->boss, "/claim-payments/{$p->id}/void", $why] : null],

            // spending
            'expense' => [9, function () use ($from, $today) {
                $till = $this->till();
                $net = $this->money(400);

                return [$till, '/expenses', ['expense_date' => $today(), 'category_id' => $this->pick($this->stock['categories']), 'description' => 'Monthly', 'net' => $net, 'vat' => $this->chance(40) ? round($net * 0.14, 2) : 0, 'paid_from' => $from(), 'branch_id' => $till->branch_id,
                    'drawer' => (string) $this->pick(['safe', 'safe', ...array_column(ExpenseDrawer::choices($till, [$till->branch_id]), 'id')])]];
            }],
            'expense from an open drawer' => [6, fn () => ($s = $this->one('cashier_shifts', "status = 'open'")) ? [$this->till($s->branch_id), '/expenses', ['expense_date' => $today(), 'category_id' => $this->pick($this->stock['categories']), 'description' => 'Tea',
                'net' => $this->money(120), 'paid_from' => 'cash', 'branch_id' => $s->branch_id, 'drawer' => (string) $s->id]] : null],
            'expense that explains a shortage' => [6, function () use ($today) {
                $till = $this->till();
                $short = array_values(array_filter(ExpenseDrawer::choices($till, [$till->branch_id]), fn ($d) => ! $d['open']));

                return $short ? [$till, '/expenses', ['expense_date' => $today(), 'category_id' => $this->pick($this->stock['categories']), 'description' => 'Forgotten', 'net' => round(($d = $this->pick($short))['left'] * $this->pick([0.5, 1, 1.5]), 2),
                    'paid_from' => 'cash', 'branch_id' => $till->branch_id, 'drawer' => (string) $d['id']]] : null;
            }],
            'void an expense' => [5, fn () => $mine($this->one('expenses', $this->chance(60) ? "status = 'posted' and shift_id is not null" : '1 = 1'), fn ($e, $till) => [$till, "/expenses/{$e->id}/void", $why + ['money' => $this->pick(['mistake', 'returned'])]])],
            // cash and bank
            ...collect(MoneyService::KINDS)->mapWithKeys(fn ($kind) => ["money: {$kind}" => [4, function () use ($kind, $from, $today) {
                $till = $this->till();
                $owed = isset(MoneyService::OWED[$kind]) ? MoneyService::owed($this->company->id, MoneyService::OWED[$kind]) : 400;

                return $owed > 0 ? [$till, '/money', ['kind' => $kind, 'amount' => $this->money($owed), 'moved_on' => $today(), 'place' => $from(), 'branch_id' => $till->branch_id,
                    'drawer' => (string) $this->pick(['safe', ...array_column(ExpenseDrawer::choices($till, [$till->branch_id]), 'id')])]] : null;
            }]])->all(),
            'void a movement' => [5, fn () => $mine($this->one('money_movements'), fn ($m, $till) => [$till, "/money/{$m->id}/void", $why + ['money' => $this->pick(['mistake', 'returned'])]])],
            'supplier bill' => [8, function () use ($today) {
                $till = $this->till();

                return [$till, '/bills', ['supplier_id' => $this->stock['supplier']->id, 'bill_date' => $today(), 'due_date' => $today(), 'vat' => $this->chance(50), 'wht' => $this->chance(50), 'wht_rate' => 1, 'branch_id' => $till->branch_id,
                    'lines' => [['category_id' => $this->stock['categories'][0], 'description' => 'Gloves', 'amount' => $this->money(500)], ['category_id' => $this->stock['categories'][1], 'description' => 'Repair', 'amount' => 33.33]]]];
            }],
            'pay a bill' => [10, fn () => $mine($this->one('supplier_bills', "status = 'posted' and payable > paid_amount"), fn ($b, $till) => [$till, "/bills/{$b->id}/pay", ['amount' => $this->money($b->payable - $b->paid_amount), 'paid_from' => $from(), 'paid_on' => $today()]])],
            'pay the bill of a shared asset' => [6, fn () => ($b = $this->one('supplier_bills', "status = 'posted' and payable > paid_amount and fixed_asset_id in (select id from fixed_assets where branch_id is null)"))
                ? [$this->boss, "/bills/{$b->id}/pay", ['amount' => $this->money($b->payable - $b->paid_amount), 'paid_from' => $from(), 'paid_on' => $today(), 'branch_id' => $this->pick([...array_keys($this->tills), null])]] : null],
            'cancel a bill' => [3, fn () => $mine($this->one('supplier_bills'), fn ($b, $till) => [$till, "/bills/{$b->id}/cancel", $why])],
            'void a bill payment' => [3, fn () => $mine($this->one('supplier_payments'), fn ($p, $till) => [$till, "/bill-payments/{$p->id}/void", $why])],

            // doctors and staff
            'run commissions' => [8, fn () => [$this->boss, '/doctors/run']],
            'cancel commissions' => [2, fn () => ($s = $this->one('commission_statements')) ? [$this->boss, "/commissions/{$s->id}/cancel", $why] : null],
            'pay a doctor' => [12, fn () => [$this->pick([...$this->tills, $this->boss]), '/doctors/'.($this->one('commission_statements', "status = 'accrued'")?->user_id ?? $this->pick($this->stock['doctors'])->id).'/pay', ['amount' => $this->money(300), 'paid_from' => $from(), 'paid_on' => $today()]]],
            'a doctor gives money back' => [8, function () use ($today, $from) {
                $owes = array_filter(array_map(fn ($d) => [$d->id, -\App\Services\CommissionService::balance($d->id)], $this->stock['doctors']), fn ($d) => $d[1] > 0.004);

                return ($d = $this->pick($owes)) ? [$this->boss, "/doctors/{$d[0]}/receive", ['amount' => $this->money($d[1]), 'received_in' => $from(), 'received_on' => $today(), 'cash_branch_id' => $this->pick(array_keys($this->tills))]] : null;
            }],
            'void a doctor payment' => [6, fn () => ($p = $this->one('doctor_payments')) ? [$this->boss, "/doctor-payments/{$p->id}/void", $why] : null],
            'prepare salaries' => [6, fn () => [$this->boss, '/payroll', ['month' => $month()]]],
            'post salaries' => [6, fn () => ($r = $this->one('payroll_runs', "status <> 'cancelled'")) ? [$this->boss, "/payroll/{$r->id}/post"] : null],
            'pay salaries' => [7, fn () => ($r = $this->one('payroll_runs', "status = 'posted'")) ? [$this->boss, "/payroll/{$r->id}/pay", ['paid_from' => $from(), 'paid_on' => $today()] + ($this->chance(50) ? ['line_ids' => [DB::table('payroll_lines')->where('run_id', $r->id)->max('id')]] : [])] : null],
            'void a salary payment' => [2, fn () => ($p = $this->one('payroll_payments')) ? [$this->boss, "/payroll-payments/{$p->id}/void", $why] : null],
            'cancel salaries' => [3, fn () => ($r = $this->one('payroll_runs')) ? [$this->boss, "/payroll/{$r->id}/cancel", $why] : null],

            // assets
            'buy an asset' => [6, function () use ($today) {
                $branch = $this->pick([...array_keys($this->tills), null]);     // null: shared by the branches
                $cost = $this->pick([1200, 999.99, 2500]);
                $funding = $this->pick(['paid', 'credit', 'loan']);
                $left = round($cost - 100, 2);

                return [$this->boss, '/assets', ['name' => 'Device', 'category' => $this->pick(['medical', 'furniture']), 'branch_id' => $branch, 'purchase_date' => $today(), 'cost' => $cost, 'salvage_value' => $this->pick([0, 100]), 'source' => 'purchase', 'life_years' => 1,
                    'start_month' => now()->format('Y-m'), 'funding' => $funding, 'paid_from' => $this->pick(['cash', 'bank', 'owner'])] + match ($funding) {
                        'paid' => [], 'credit' => ['down_payment' => 100, 'supplier_id' => $this->stock['supplier']->id, 'plan' => [['mode' => 'amount', 'value' => $left, 'due_date' => now()->addMonth()->toDateString()]]],
                        'loan' => ['down_payment' => 100, 'lender' => 'Bank', 'loan_rows' => [['due_date' => now()->addMonth()->toDateString(), 'principal' => 500, 'interest' => 20], ['due_date' => now()->addMonths(2)->toDateString(), 'principal' => round($left - 500, 2), 'interest' => 9.99]]],
                    }];
            }],
            'depreciation' => [12, fn () => [$this->boss, '/assets/depreciation', ['month' => $month()]]],
            'cancel depreciation' => [5, fn () => ($r = $this->one('depreciation_runs')) ? [$this->boss, "/assets/depreciation/{$r->id}/cancel", $why] : null],
            'sell an asset' => [3, fn () => ($a = $this->one('fixed_assets')) ? [$this->boss, "/assets/{$a->id}/dispose", ['date' => $today()] + ($this->chance(60) ? ['method' => 'sold', 'proceeds' => $this->money(1500), 'proceeds_to' => $from()] : ['method' => 'scrapped'])] : null],
            'remove an asset' => [4, fn () => ($a = $this->one('fixed_assets')) ? [$this->boss, "/assets/{$a->id}/cancel", $why] : null],
            'pay a loan' => [6, fn () => ($i = $this->one('loan_installments', "status = 'due'")) ? [$this->boss, "/loan-installments/{$i->id}/pay", ['paid_from' => $from(), 'paid_on' => $today()]] : null],
            'void a loan payment' => [2, fn () => ($i = $this->one('loan_installments', "status = 'paid'")) ? [$this->boss, "/loan-installments/{$i->id}/void", $why] : null],
            'pay the tax office' => [4, fn () => [$this->boss, '/tax/payments', ['kind' => $this->pick(['vat', 'wht']), 'amount' => $this->money(60), 'paid_from' => $from(), 'paid_on' => $today(), 'cash_branch_id' => $this->pick([...array_keys($this->tills), null])]]],
        ];
    }

    // ── the checks ──────────────────────────────────────────────────────

    private function check(): void
    {
        $bad = array_values(array_filter(BooksCheck::run($this->company->id)['checks'], fn ($c) => ! $c['ok']));
        $this->assertSame([], $bad, 'The checks of the app do not agree. '.$this->story());

        $c = $this->company->id;
        $found = [];
        $equal = function (string $what, $books, $documents) use (&$found) {
            if (abs((float) $books - (float) $documents) > 0.004) {
                $found[] = "{$what}: the books say {$books}, the documents say {$documents}";
            }
        };
        $none = function (string $what, string $sql) use (&$found) {
            foreach (DB::select($sql) as $row) {
                $found[] = $what.': '.json_encode($row);
            }
        };
        $sum = fn (string $sql) => (float) (DB::selectOne("select {$sql} as x")->x ?? 0);

        $raw = "journal_lines l join journal_entries e on e.id = l.journal_entry_id join accounts a on a.id = l.account_id where e.company_id = {$c}";
        $ledger = fn (string $like, ?int $branch = null) => $sum("(select coalesce(sum(l.debit) - sum(l.credit), 0) from {$raw} and a.code like '{$like}'".($branch ? " and e.branch_id = {$branch}" : '').')');

        // an operation that was undone, or never happened, leaves nothing on any account
        foreach (['Invoice' => ['invoices', "status <> 'issued'"], 'Payment' => ['payments', "status = 'voided'"], 'PackageSession' => ['package_sessions', "status = 'voided'"], 'ClaimPayment' => ['claim_payments', "status = 'voided'"],
            'Expense' => ['expenses', "status = 'voided'"], 'SupplierBill' => ['supplier_bills', "status = 'cancelled'"], 'SupplierPayment' => ['supplier_payments', "status = 'voided'"], 'CommissionStatement' => ['commission_statements', "status = 'cancelled'"],
            'DoctorPayment' => ['doctor_payments', "status = 'voided'"], 'PayrollRun' => ['payroll_runs', "status <> 'posted'"], 'PayrollPayment' => ['payroll_payments', "status = 'voided'"], 'DepreciationRun' => ['depreciation_runs', "status = 'cancelled'"],
            'FixedAsset' => ['fixed_assets', "status = 'cancelled'"], 'MoneyMovement' => ['money_movements', "status = 'voided'"]] as $class => [$table, $undone]) {
            $type = addslashes("App\\Models\\{$class}");
            $none("{$class} that was undone still has money on an account",
                "select d.id, a.code, sum(l.debit) - sum(l.credit) as left_over from {$table} d join journal_entries e on e.source_type = '{$type}' and e.source_id = d.id join journal_lines l on l.journal_entry_id = e.id join accounts a on a.id = l.account_id where d.company_id = {$c} and d.{$undone} group by d.id, a.code having abs(sum(l.debit) - sum(l.credit)) > 0.004");
        }

        // every issued invoice: its entry carries the two shares, and what was paid on it is what its receipts say
        $none('An issued invoice and its entry', "select i.id, i.patient_share, i.insurer_share, x.p, x.n from invoices i left join (select e.source_id, sum(if(a.code = '1100', l.debit - l.credit, 0)) p, sum(if(a.code = '1110', l.debit - l.credit, 0)) n
            from journal_entries e join journal_lines l on l.journal_entry_id = e.id join accounts a on a.id = l.account_id where e.company_id = {$c} and e.source_type = 'App\\\\Models\\\\Invoice' group by e.source_id) x on x.source_id = i.id
            where i.company_id = {$c} and i.status = 'issued' and (abs(i.patient_share - coalesce(x.p, 0)) > 0.004 or abs(i.insurer_share - coalesce(x.n, 0)) > 0.004)");
        $none('An invoice and its receipts', "select i.id, i.status, i.paid_amount, x.v from (select i.id, coalesce((select sum(if(p.type = 'refund', -p.amount, p.cleared)) from payments p where p.invoice_id = i.id and p.status = 'posted' and p.type in ('payment', 'credit_applied', 'refund')), 0)
            - coalesce((select sum(n.refund_amount) from credit_notes n where n.invoice_id = i.id and n.settlement = 'credit'), 0) v from invoices i where i.company_id = {$c}) x join invoices i on i.id = x.id where abs(i.paid_amount - x.v) > 0.004");
        $none('An invoice and its credit notes', "select i.id, i.credited_amount, i.insurer_credited_amount from invoices i left join (select invoice_id, sum(patient_total) p, sum(insurer_total) n from credit_notes group by invoice_id) x on x.invoice_id = i.id
            where i.company_id = {$c} and (abs(i.credited_amount - coalesce(x.p, 0)) > 0.004 or abs(i.insurer_credited_amount - coalesce(x.n, 0)) > 0.004)");
        $none('Paid more than the invoice', "select id, patient_share, paid_amount, credited_amount from invoices where company_id = {$c} and status = 'issued' and (paid_amount < -0.004 or paid_amount + credited_amount > patient_share + 0.004)");
        $none('Credited more than was sold', "select l.id, l.quantity, sum(n.quantity) q from invoice_lines l join credit_note_lines n on n.invoice_line_id = l.id where l.company_id = {$c} group by l.id, l.quantity having sum(n.quantity) > l.quantity");

        // claims
        $none('An invoice in two claims', "select invoice_id, count(*) n from claim_invoices where company_id = {$c} and state = 'open' group by invoice_id having count(*) > 1");
        $none('A claim and its payments', "select c.id, c.paid_amount, c.withheld_amount, x.g, x.w from claims c left join (select claim_id, sum(gross) g, sum(withheld) w from claim_payments where status = 'posted' group by claim_id) x on x.claim_id = c.id
            where c.company_id = {$c} and (abs(c.paid_amount - coalesce(x.g, 0)) > 0.004 or abs(c.withheld_amount - coalesce(x.w, 0)) > 0.004)");
        $none('What the insurer paid on an invoice', "select i.id, i.insurer_paid_amount, i.insurer_written_off_amount, i.insurer_share from invoices i where i.company_id = {$c} and (
            abs(i.insurer_paid_amount - coalesce((select sum(pl.cleared) from claim_payment_lines pl join claim_payments p on p.id = pl.claim_payment_id join claim_invoices ci on ci.id = pl.claim_invoice_id where ci.invoice_id = i.id and p.status = 'posted'), 0)) > 0.004
            or abs(i.insurer_written_off_amount - coalesce((select sum(w.amount) from claim_writeoffs w where w.invoice_id = i.id), 0)) > 0.004
            or i.insurer_paid_amount + i.insurer_written_off_amount + i.insurer_credited_amount > i.insurer_share + 0.004)");

        // packages: what was earned is what the sessions say, and never more than the price
        $none('A package and its sessions', "select p.id, p.status, p.sessions_used, p.recognized, x.n, x.v from patient_packages p left join (select patient_package_id, count(*) n, sum(value) v from package_sessions where status = 'given' group by patient_package_id) x on x.patient_package_id = p.id
            where p.company_id = {$c} and (p.sessions_used <> coalesce(x.n, 0) or p.sessions_used > p.sessions_total or p.recognized > p.value + 0.004 or (p.status <> 'expired' and abs(p.recognized - coalesce(x.v, 0)) > 0.004) or (p.status = 'completed' and abs(p.recognized - p.value) > 0.004))");

        // a patient never has less than nothing
        $none('A credit below zero', "select id, credit from (select pt.id, coalesce((select sum(if(p.type = 'advance', p.amount, -p.amount)) from payments p where p.patient_id = pt.id and p.status = 'posted' and (p.type in ('advance', 'credit_applied') or (p.type = 'refund' and p.source = 'credit'))), 0)
            + coalesce((select sum(refund_amount) from credit_notes n where n.patient_id = pt.id and n.settlement = 'credit'), 0) + coalesce((select sum(released) from patient_packages k where k.patient_id = pt.id and k.status = 'cancelled'), 0) credit from patients pt where pt.company_id = {$c}) t where credit < -0.004");

        // suppliers, doctors, salaries, assets, loans
        $equal('Supplier bills paid', $sum("(select coalesce(sum(paid_amount), 0) from supplier_bills where company_id = {$c})"), $sum("(select coalesce(sum(amount), 0) from supplier_payments where company_id = {$c} and status = 'posted')"));
        $none('A bill paid too much', "select id, payable, paid_amount from supplier_bills where company_id = {$c} and (paid_amount > payable + 0.004 or (status = 'cancelled' and paid_amount > 0.004))");
        $equal('Owed to doctors (2010)', -$ledger('2010'), $sum("(select coalesce(sum(total), 0) from commission_statements where company_id = {$c} and status <> 'cancelled') - (select coalesce(sum(amount), 0) from doctor_payments where company_id = {$c} and status = 'posted')"));
        $equal('Owed to staff (2200)', -$ledger('2200'), $sum("(select coalesce(sum(net), 0) from payroll_runs where company_id = {$c} and status = 'posted') - (select coalesce(sum(amount), 0) from payroll_payments where company_id = {$c} and status = 'posted')"));
        $equal('Assets (1300, 1310)', $ledger('13_0') - $ledger('1390'), $sum("(select coalesce(sum(cost), 0) from fixed_assets where company_id = {$c} and status = 'active')"));
        $equal('Depreciation so far (1390)', -$ledger('1390'), $sum("(select coalesce(sum(accumulated + opening_accumulated), 0) from fixed_assets where company_id = {$c} and status = 'active')"));
        $equal('Loans (2500)', -$ledger('2500'), $sum("(select coalesce(sum(i.principal), 0) from loan_installments i join loans n on n.id = i.loan_id where i.company_id = {$c} and i.status = 'due' and n.status <> 'cancelled')"));

        // the revenue of services: invoices less credit notes, plus what packages earned
        $equal('Revenue (4010 to 4060)', -($ledger('40%') - $ledger('4090')), $sum("(select coalesce(sum(l.amount), 0) from invoice_lines l join invoices i on i.id = l.invoice_id where i.company_id = {$c} and i.status = 'issued' and l.package_id is null) - (select coalesce(sum(subtotal), 0) from credit_notes where company_id = {$c})
            + (select coalesce(sum(recognized), 0) from patient_packages where company_id = {$c})"));

        // cash of every branch and the bank, document by document; neither is ever below zero
        $cash = fn (string $m, string $b) => $sum("(select coalesce(sum(if(type = 'refund', -amount, amount)), 0) from payments where company_id = {$c} and status = 'posted' and type <> 'credit_applied' and method ".($m === 'cash' ? "= 'cash'" : "<> 'cash'")." {$b})
            - (select coalesce(sum(total), 0) from expenses where company_id = {$c} and status = 'posted' and paid_from = '{$m}' {$b}) - (select coalesce(sum(amount), 0) from supplier_payments where company_id = {$c} and status = 'posted' and paid_from = '{$m}' {$b})
            - (select coalesce(sum(amount), 0) from doctor_payments where company_id = {$c} and status = 'posted' and paid_from = '{$m}' {$b}) - (select coalesce(sum(amount), 0) from payroll_payments where company_id = {$c} and status = 'posted' and paid_from = '{$m}' {$b})
            - (select coalesce(sum(amount), 0) from tax_payments where company_id = {$c} and status = 'posted' and paid_from = '{$m}' {$b})
            - (select coalesce(sum(if(funding = 'paid', cost, down_payment)), 0) from fixed_assets f join journal_entries e on e.id = f.purchase_entry_id where f.company_id = {$c} and f.status <> 'cancelled' and f.paid_from = '{$m}' ".str_replace('branch_id', 'e.branch_id', $b).")
            + (select coalesce(sum(if(kind = '".($m === 'cash' ? 'to_cash' : 'to_bank')."', amount, if(place <> '{$m}', 0, if(kind = 'owner_in', amount, -amount)))), 0) from money_movements where company_id = {$c} and status = 'posted' {$b})
            - (select coalesce(sum(i.principal + i.interest), 0) from loan_installments i join loans n on n.id = i.loan_id where i.company_id = {$c} and i.status = 'paid' and i.paid_from = '{$m}' {$b})
            + (select coalesce(sum(l.debit), 0) from fixed_assets f join journal_entries e on (e.id = f.disposal_entry_id or (e.source_type = 'App\\\\Models\\\\FixedAsset' and e.source_id = f.id and e.memo like 'Cash of: Sold%')) join journal_lines l on l.journal_entry_id = e.id join accounts a on a.id = l.account_id and a.code = '".($m === 'cash' ? '1000' : '1010')."' where f.company_id = {$c} ".str_replace('branch_id', 'e.branch_id', $b).')
            '.($m === 'cash' ? "+ (select coalesce(sum(variance), 0) from cashier_shifts where company_id = {$c} and status = 'closed' {$b})
                + (select coalesce(sum(x.total), 0) from expenses x where x.company_id = {$c} and x.status = 'posted' {$b} and x.id in (select e.source_id from {$raw} and e.source_type = 'App\\\\Models\\\\Expense' and a.code = '5910'))
                + (select coalesce(sum(x.amount), 0) from money_movements x where x.company_id = {$c} and x.status = 'posted' {$b} and x.id in (select e.source_id from {$raw} and e.source_type = 'App\\\\Models\\\\MoneyMovement' and a.code = '5910'))
                + (select coalesce(sum(l.debit - l.credit), 0) from {$raw} and e.source_type = 'App\\\\Models\\\\CashierShift' and e.memo like '%voided' and a.code = '1000' ".str_replace('branch_id', 'e.branch_id', $b).')' : "+ (select coalesce(sum(net), 0) from claim_payments where company_id = {$c} and status = 'posted')"));
        foreach ($this->tills as $branch => $till) {
            $equal("Cash of branch {$branch}", $mine = $ledger('1000', $branch), 6000 + $cash('cash', "and branch_id = {$branch}"));
            if ($mine < -0.004) {
                $found[] = "Cash of branch {$branch} is below zero: {$mine}";
            }
        }
        $equal('Cash with no branch', $ledger('1000'), array_sum(array_map(fn ($b) => $ledger('1000', $b), array_keys($this->tills))));
        $equal('The bank', $bank = $ledger('1010'), 9000 + $cash('bank', ''));
        if ($bank < -0.004) {
            $found[] = "The bank is below zero: {$bank}";
        }

        // drawers: a closed one still says what its receipts say, an open one never holds less than nothing
        $none('A drawer', "select s.id, s.status, s.expected_cash, x.v from (select s.id, s.opening_float + coalesce((select sum(if(p.type = 'refund', -p.amount, p.amount)) from payments p where p.shift_id = s.id and p.status = 'posted' and p.method = 'cash' and p.type <> 'credit_applied'), 0)
                - coalesce((select sum(x.total) from expenses x where x.shift_id = s.id and (x.status = 'posted' or x.voided_at > s.closed_at) and x.id not in (select e.source_id from {$raw} and e.source_type = 'App\\\\Models\\\\Expense' and a.code = '5910')), 0)
                - coalesce((select sum(x.amount) from money_movements x where x.shift_id = s.id and (x.status = 'posted' or x.voided_at > s.closed_at) and x.id not in (select e.source_id from {$raw} and e.source_type = 'App\\\\Models\\\\MoneyMovement' and a.code = '5910')), 0) v
            from cashier_shifts s where s.company_id = {$c}) x join cashier_shifts s on s.id = x.id where x.v < -0.004 or (s.status = 'closed' and abs(s.expected_cash - x.v) > 0.004)");

        // numbers run on without a gap or a repeat, month by month
        foreach (['journal_entries' => ['number_ym', 'number_seq'], 'payments' => ['series_ym', 'seq'], 'credit_notes' => ['series_ym', 'seq'], 'invoices' => ['series_ym', 'seq'], 'claims' => ['series_ym', 'seq']] as $table => [$ym, $seq]) {
            $none("Numbers of {$table}", "select {$ym}, count(*) n, max({$seq}) last from {$table} where company_id = {$c} and {$seq} is not null group by {$ym} having count(*) <> max({$seq}) or count(distinct {$seq}) <> count(*)");
        }

        $this->assertSame([], $found, 'The documents and the books do not agree. '.$this->story());
    }
}
