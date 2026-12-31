<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\CreditNote;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\Investigation;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\QueueEntry;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Visit;
use App\Services\AttentionService;
use App\Services\DashboardService;
use App\Services\JournalService;
use App\Services\PatientCredit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\TestCase;

/**
 * Decision B-1, the lists: somebody who works in one branch sees the rows, the counters, the totals and the Excel files of that
 * branch, and somebody who is not pinned sees what they saw before.
 */
class BranchListsTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsBranches;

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

    private function props(User $user, string $uri): array
    {
        Cache::flush();

        return json_decode(json_encode($this->actingAs($user->fresh())->get($uri)->assertOk()->viewData('page')['props']), true);
    }

    private function owner(): User
    {
        return $this->makeUser(UserRole::Owner, $this->company);
    }

    /** Pages of the operation (the books of the group are not here: they are the same for whoever the owner lets in). */
    private const PAGES = [
        '/dashboard', '/appointments', '/appointments?view=week', '/queue', '/patients', '/invoices', '/cashier', '/claims', '/claims?tab=aging', '/packages', '/lab', '/radiology', '/bills', '/bills/new',
        '/expenses', '/assets', '/assets?tab=financing', '/assets?tab=depreciation', '/assets/create', '/employees', '/employees/create', '/attendance', '/attendance?tab=leave', '/doctors', '/doctors?tab=ct',
        '/reports/revenue', '/reports/visits', '/reports/patients', '/reports/doctors', '/reports/insurance', '/reports/lab', '/reports/cash', '/reports/people',
    ];

    public function test_no_list_or_report_names_a_record_of_another_branch(): void
    {
        $mine = $this->fillBranch($this->maadi);
        $theirs = $this->fillBranch($this->helio);
        foreach ([$mine, $theirs] as $rows) {
            $rows[Visit::class]->update(['status' => 'finished', 'finished_at' => now()]);
        }
        $names = ['Patient of', 'Doctor of', 'Cashier of', 'Desk of', 'Employee of', 'Device', 'Bank', 'Rent'];
        $numbers = collect($theirs)->reject(fn ($r) => $r instanceof User)->map(fn ($r) => $r->getAttributes()['number'] ?? null)->filter(fn ($n) => is_string($n))->map(fn ($n) => "\"{$n}\"")->values()->all();
        $this->assertGreaterThan(10, count($numbers));

        $people = [$this->managerWithEverything()];
        foreach ([UserRole::Cashier, UserRole::Receptionist, UserRole::Nurse, UserRole::LabTech, UserRole::HrOfficer, UserRole::Accountant, UserRole::Doctor] as $role) {
            $people[] = $this->pinned($role);
        }
        $leaks = [];
        $opened = [];
        foreach ($people as $user) {
            foreach (self::PAGES as $uri) {
                if ($user->role === 'accountant' && $uri === '/dashboard') {
                    continue;   // the accountant's dashboard is the position of the books of the group
                }
                Cache::flush();
                $r = $this->actingAs($user->fresh())->get($uri);
                if ($r->getStatusCode() === 403) {
                    continue;
                }
                $r->assertOk();
                $opened[$uri] = true;
                $json = json_encode($r->viewData('page')['props'], JSON_UNESCAPED_UNICODE);
                foreach ($names as $n) {
                    if ($n === 'Doctor of' && $uri === '/packages') {
                        continue;   // a session is given by any doctor of the group
                    }
                    if (str_contains($json, "{$n} Heliopolis")) {
                        $leaks[] = "{$user->role} {$uri}: {$n} Heliopolis";
                    }
                }
                foreach ($numbers as $n) {
                    if (str_contains($json, $n)) {
                        $leaks[] = "{$user->role} {$uri}: number {$n}";
                    }
                }
            }
        }

        $this->assertSame([], $leaks, "\nA list shows a record of another branch:\n  ".implode("\n  ", $leaks));
        $this->assertSame([], array_diff(self::PAGES, array_keys($opened)), 'Nobody could open these pages, so they were not checked.');
    }

    public function test_every_counter_and_total_is_of_the_branch_for_a_pinned_person_and_of_all_for_the_owner(): void
    {
        $this->fillBranch($this->maadi);
        $this->fillBranch($this->helio);
        $manager = $this->managerWithEverything();
        $owner = $this->owner();

        // [page, what is read, for the manager, for the owner]
        foreach ([
            ['/invoices', 'counts.all', 2, 4], ['/invoices', 'counts.issued', 2, 4], ['/invoices', 'tiles.invoiced', 600, 1200], ['/invoices', 'tiles.patients', 360, 720], ['/invoices', 'tiles.insurers', 240, 480], ['/invoices', 'invoices.total', 2, 4],
            ['/claims', 'counts.all', 1, 2], ['/claims', 'tiles.sent', 240, 480], ['/claims', 'tiles.collected', 100, 200], ['/claims', 'claims.total', 1, 2],
            ['/packages', 'counts.all', 1, 2], ['/packages', 'packages.total', 1, 2],
            ['/bills', 'bills.total', 1, 2], ['/bills', 'owed', 400, 800], ['/bills', 'late', 400, 800],
            ['/expenses', 'expenses.total', 1, 2], ['/expenses', 'month_total', 200, 400],
            ['/assets', 'assets.total', 1, 2], ['/assets', 'tiles.cost', 1200, 2400],
            ['/employees', 'tiles.headcount', 1, 2], ['/employees', 'rows.total', 1, 2],
        ] as [$uri, $path, $forManager, $forOwner]) {
            $this->assertEquals($forManager, data_get($this->props($manager, $uri), $path), "{$uri} {$path} (manager)");
            $this->assertEquals($forOwner, data_get($this->props($owner, $uri), $path), "{$uri} {$path} (owner)");
        }

        foreach ([['/claims?tab=aging', 'aging.total', 240, 480]] as [$uri, $path, $forManager, $forOwner]) {
            $this->assertEquals($forManager, data_get($this->props($manager, $uri), $path));
            $this->assertEquals($forOwner, data_get($this->props($owner, $uri), $path));
        }
        // the books cannot be compared for one branch: the entries of what insurers pay carry none
        $this->assertNull($this->props($manager, '/claims?tab=aging')['aging']['difference']);
        $this->assertNotNull($this->props($owner, '/claims?tab=aging')['aging']['difference']);
        $this->assertCount(1, $this->props($manager, '/assets')['financing']['loans']);
        $this->assertCount(2, $this->props($owner, '/assets')['financing']['loans']);
        $this->assertCount(1, $this->props($manager, '/attendance')['leaves']);
        $this->assertCount(2, $this->props($owner, '/attendance')['leaves']);
        $this->assertCount(1, $this->props($manager, '/doctors')['doctors']);
        $this->assertCount(2, $this->props($owner, '/doctors')['doctors']);
        $this->assertCount(1, $this->props($manager, '/doctors')['recent']);
        $this->assertCount(1, $this->props($manager, '/cashier')['others']);
        $this->assertCount(2, $this->props($owner, '/cashier')['others']);
        $this->assertCount(1, $this->props($manager, '/dashboard')['alerts']);
        $this->assertCount(2, $this->props($owner, '/dashboard')['alerts']);
        $this->assertCount(1, $this->props($manager, '/appointments')['waiting']);
        $this->assertCount(2, $this->props($owner, '/appointments')['waiting']);
    }

    public function test_depreciation_is_not_shown_to_a_pinned_person(): void
    {
        $this->fillBranch($this->maadi);
        $p = $this->props($this->managerWithEverything(), '/assets?tab=depreciation');
        $this->assertSame(['register', false, null, null, []], [$p['tab'], $p['can_depreciate'], $p['agreement'], $p['preview'], $p['runs']]);

        $p = $this->props($this->owner(), '/assets?tab=depreciation');
        $this->assertSame(['depreciation', true], [$p['tab'], $p['can_depreciate']]);
        $this->assertNotNull($p['agreement']);
        $this->assertNotNull($p['preview']);
    }

    public function test_the_excel_files_hold_the_rows_of_the_branch(): void
    {
        $mine = $this->fillBranch($this->maadi);
        $theirs = $this->fillBranch($this->helio);
        $manager = $this->managerWithEverything();

        foreach (['/expenses' => Expense::class, '/bills' => SupplierBill::class] as $uri => $class) {
            foreach ([[$manager, false], [$this->owner(), true]] as [$user, $seesTheirs]) {
                Cache::flush();
                $r = $this->actingAs($user)->get("{$uri}?export=xlsx")->assertOk();
                $file = tempnam(sys_get_temp_dir(), 'x');
                file_put_contents($file, $r->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse ? file_get_contents($r->baseResponse->getFile()->getPathname()) : ($r->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $r->streamedContent() : $r->getContent()));
                $zip = new \ZipArchive();
                $this->assertTrue($zip->open($file) === true, "{$uri} did not answer with an Excel file");
                $text = '';
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $text .= $zip->getFromIndex($i);
                }
                unlink($file);
                $this->assertStringContainsString($mine[$class]->number, $text);
                $this->assertSame($seesTheirs, str_contains($text, $theirs[$class]->number), "{$uri} {$user->role}");
            }
        }
    }

    public function test_the_numbers_of_unpaid_invoices_match_the_rows_of_the_list(): void
    {
        $this->invoiceIn($this->maadi, $this->patient(), 300, ['invoice_date' => '2026-09-01']);
        $this->invoiceIn(null, $this->patient(), 200, ['invoice_date' => '2026-09-01', 'is_opening' => true]);
        $this->invoiceIn($this->helio, $this->patient(), 900, ['invoice_date' => '2026-09-01']);
        $manager = $this->managerWithEverything();

        $this->assertSame(2, $this->props($manager, '/invoices?status=unpaid')['invoices']['total']);
        $dash = $this->props($manager, '/dashboard')['dash'];
        $this->assertEquals(['value' => 2, 'amount' => 500], $dash['tiles']['unpaid']);
        $old = collect($dash['attention'])->firstWhere('key', 'unpaid_old');
        $this->assertEquals([2, 500], [$old['count'], $old['amount']]);
        $owing = collect($this->props($manager, '/reports/patients')['report']['blocks'])->firstWhere('key', 'top_owing');
        $this->assertEquals(500, collect($owing['rows'])->sum('owed'));
    }

    public function test_the_attention_list_counts_the_branch(): void
    {
        foreach ([$this->maadi, $this->helio] as $b) {
            $rows = $this->fillBranch($b);
            $rows[\App\Models\Claim::class]->update(['status' => 'rejected']);
            $rows[\App\Models\EmployeeDocument::class]->update(['expires_on' => '2026-11-10']);
        }
        $count = function (User $u) {
            $this->actingAs($u->fresh());

            return collect(DashboardService::build($u->fresh())['attention'])->pluck('count', 'key')->all();
        };

        $accountant = $this->pinned(UserRole::Accountant);
        foreach (['claims_rejected' => $accountant, 'bills_due' => $accountant, 'loans_due' => $accountant, 'leave_waiting' => $this->managerWithEverything()] as $key => $user) {
            $this->assertSame(1, $count($user)[$key] ?? 0, "{$key} for {$user->role}");
            $this->assertSame(2, $count($this->owner())[$key] ?? 0, "{$key} for the owner");
        }
        $this->assertArrayNotHasKey('depreciation_due', $count($accountant));
        $this->assertArrayHasKey('depreciation_due', $count($this->makeUser(UserRole::Accountant, $this->company)));
        $hr = $this->pinned(UserRole::HrOfficer);
        $this->assertSame(1, $count($hr)['documents_expiring']);
        $this->assertSame([1, 1, 1], array_map(fn ($k) => $this->props($hr, '/dashboard')['dash']['tiles'][$k]['value'], ['people', 'leave', 'documents']));

        // somebody without a branch is not in the staff list of the branch, so the numbers leave them out too
        $free = $this->row(Employee::class, ['name' => 'Group driver', 'job_title' => 'Driver', 'department' => 'operations', 'join_date' => '2026-01-01', 'status' => 'active']);
        $this->row(\App\Models\EmployeeDocument::class, ['employee_id' => $free->id, 'name' => 'id.pdf', 'path' => 'x', 'expires_on' => '2026-11-10']);
        $listed = $this->props($hr, '/employees')['rows']['data'];
        $tiles = $this->props($hr, '/dashboard')['dash']['tiles'];
        $this->assertSame([count($listed), 1, 1], [$tiles['people']['value'], $tiles['documents']['value'], $count($hr)['documents_expiring']]);
        $everywhere = $this->makeUser(UserRole::HrOfficer, $this->company);
        $this->assertSame([3, 3], [$count($this->owner())['documents_expiring'], $this->props($everywhere, '/dashboard')['dash']['tiles']['people']['value']]);

        // the papers of somebody who left are nobody's job any more, here as on the staff page
        Employee::withoutGlobalScopes()->where('branch_id', $this->maadi->id)->update(['status' => 'left']);
        foreach ([[$hr, 0], [$everywhere, 2]] as [$user, $papers]) {
            $this->assertSame([$papers, $papers, $papers], [$this->props($user, '/employees')['tiles']['expiring'], $this->props($user, '/dashboard')['dash']['tiles']['documents']['value'], $count($user)['documents_expiring'] ?? 0]);
        }
    }

    public function test_a_cashier_who_moved_is_still_reminded_of_the_shift_they_left_open(): void
    {
        $cashier = $this->pinned(UserRole::Cashier, $this->helio);
        $other = $this->pinned(UserRole::Cashier);
        $this->shiftIn($this->helio, $cashier, ['opened_at' => now()->subDays(2)]);
        $alert = function (User $u, int $picked = 0) {
            $this->actingAs($u->fresh())->withSession(['branch_id' => $picked]);
            session(['branch_id' => $picked]);

            return collect(AttentionService::items($u->fresh()))->firstWhere('key', 'shift_open_old')['count'] ?? 0;
        };

        $this->assertSame([1, 0], [$alert($cashier), $alert($other)]);
        $cashier->update(['branch_id' => $this->maadi->id]);
        $this->assertSame([1, 0], [$alert($cashier), $alert($other)]);

        // the switcher still narrows it for somebody who works in all branches
        $this->assertSame([1, 1, 0], [$alert($this->owner()), $alert($this->owner(), $this->helio->id), $alert($this->owner(), $this->maadi->id)]);
    }

    public function test_a_doctor_sees_their_own_patients_and_appointments_of_another_branch(): void
    {
        $doctor = $this->pinned(UserRole::Doctor, $this->helio, ['name' => 'Dr. Moved']);
        $colleague = $this->pinned(UserRole::Doctor, $this->helio);
        $made = fn (User $d, string $time) => Appointment::factory()->create(['company_id' => $this->company->id, 'branch_id' => $this->helio->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $d->id, 'starts_at' => "2026-11-02 {$time}:00", 'ends_at' => "2026-11-02 {$time}:20", 'status' => 'booked']);
        $mine = $made($doctor, '11:00');
        $missed = $made($doctor, '12:00');
        $missed->update(['status' => 'noshow']);
        $made($colleague, '13:00');
        $enter = fn (User $d) => $this->row(QueueEntry::class, ['branch_id' => $this->helio->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $d->id, 'queue_date' => today(), 'status' => 'waiting', 'arrived_at' => now()]);
        $entry = $enter($doctor);
        $enter($colleague);
        $doctor->update(['branch_id' => $this->maadi->id]);

        $day = $this->props($doctor, '/appointments?date=2026-11-02');
        $this->assertEqualsCanonicalizing([$mine->id, $missed->id], array_column($day['appointments'], 'id'));
        $this->assertSame([$missed->id], array_column($day['noshows'], 'id'));
        $this->assertSame(2, $this->props($doctor, '/appointments?date=2026-11-02&view=week')['week'][$doctor->id]['2026-11-02'] ?? null);
        $queue = $this->props($doctor, '/queue');
        $this->assertSame([$entry->id], array_column($queue['entries'], 'id'));
        $this->assertSame([$mine->id], array_column($queue['expected'], 'id'));
        $this->assertSame(1, $queue['queue_waiting']);
        // each one says where, because he works here now
        $this->assertSame(['Heliopolis', 'Heliopolis', 'Heliopolis'], [$queue['entries'][0]['elsewhere']['name'], $queue['expected'][0]['elsewhere']['name'], $day['appointments'][0]['elsewhere']['name']]);

        $this->assertSame('Heliopolis', $day['noshows'][0]['elsewhere']['name']);

        // the rest of the new branch sees none of them, and the branch switcher works as before
        $desk = $this->pinned(UserRole::Receptionist);
        $this->assertSame([[], [], 0], [$this->props($desk, '/appointments?date=2026-11-02')['appointments'], $this->props($desk, '/queue')['entries'], $this->props($desk, '/queue')['queue_waiting']]);
        $free = $this->managerWithEverything();
        $free->update(['branch_id' => null]);
        $this->assertNull($this->props($free, '/queue')['entries'][0]['elsewhere']);
        $this->assertCount(2, $this->props($free, '/queue')['entries']);
        $this->withSession(['branch_id' => $this->maadi->id]);
        $this->assertCount(0, $this->props($free, '/queue')['entries']);
    }

    public function test_the_queue_offers_an_invoice_only_when_it_opens(): void
    {
        $manager = $this->managerWithEverything();
        $manager->update(['sees_patients' => true]);
        foreach ([$this->helio, $this->maadi] as $branch) {
            $about = ['branch_id' => $branch->id, 'patient_id' => $this->patient()->id, 'doctor_id' => $manager->id];
            $entry = $this->row(QueueEntry::class, $about + ['queue_date' => today(), 'status' => 'billing', 'arrived_at' => now()]);
            $visit = $this->row(\App\Models\Visit::class, $about + ['queue_entry_id' => $entry->id, 'visit_date' => today(), 'status' => 'finished']);
            $invoices[$branch->id] = $this->invoiceIn($branch, Patient::query()->withoutGlobalScopes()->find($about['patient_id']), 300, ['visit_id' => $visit->id])->id;
        }
        $offered = fn (User $u) => collect($this->props($u, '/queue')['entries'])->pluck('invoice_id')->sort()->values()->all();

        $this->assertSame([null, $invoices[$this->maadi->id]], $offered($manager));
        $this->assertSame(array_values($invoices), $offered($this->owner()));
    }

    public function test_a_test_of_another_branch_names_the_branch(): void
    {
        $rows = $this->fillBranch($this->helio)[Investigation::class];
        $own = $this->fillBranch($this->maadi)[Investigation::class];
        $manager = $this->managerWithEverything();

        $this->assertSame('Heliopolis', $this->props($manager, "/investigations/{$rows->id}")['branch']['name']);
        $this->assertNull($this->props($manager, "/investigations/{$own->id}")['branch']);
        $this->assertNull($this->props($this->owner(), "/investigations/{$rows->id}")['branch']);
    }

    public function test_a_journal_entry_links_only_to_a_document_the_person_may_open(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $ours = $this->fillBranch($this->maadi);
        $kinds = [Invoice::class, Payment::class, CreditNote::class, \App\Models\Claim::class, \App\Models\ClaimPayment::class, \App\Models\PatientPackage::class, \App\Models\PackageSession::class, SupplierBill::class, \App\Models\SupplierPayment::class, Expense::class];
        $lines = [['account' => '1100', 'debit' => 300, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 300]];
        $entries = [];
        foreach ([$this->helio->id => $theirs, $this->maadi->id => $ours] as $branch => $rows) {
            foreach ($kinds as $kind) {
                $entries[$branch][class_basename($kind)] = JournalService::post($this->company->id, '2026-11-02', class_basename($kind), $lines, $rows[$kind], $branch);
            }
        }
        $people = ['tied' => $this->pinned(UserRole::Accountant), 'free' => $this->makeUser(UserRole::Accountant, $this->company), 'auditor' => $this->makeUser(UserRole::Auditor, $this->company), 'manager' => $this->managerWithEverything()];

        foreach ($people as $who => $user) {
            $rows = collect($this->props($user, '/auditor/ledger/1100?from=2026-11-01&to=2026-11-30')['rows'])->keyBy('entry_id');
            foreach ($entries as $branch => $set) {
                foreach ($set as $kind => $entry) {
                    $url = $this->props($user, "/auditor/journal/{$entry->id}")['entry']['source']['url'];
                    $this->assertSame($url, $rows[$entry->id]['source']['url'], "{$who} {$kind}: the statement and the entry agree");
                    if ($url !== null) {
                        $this->props($user, $url);   // opens
                    }
                    $package = in_array($kind, ['PatientPackage', 'PackageSession'], true);   // a manager opens the ones of the other branch from the patient file, an accountant has no packages screen
                    $here = $branch === $this->maadi->id;
                    $opens = match ($who) {
                        'free' => ! $package,
                        'tied' => $here && ! $package,
                        'manager' => $here || $package,
                        'auditor' => null,
                    };
                    if ($opens !== null) {
                        $this->assertSame($opens, $url !== null, "{$who} {$kind} ".($here ? 'here' : 'there'));
                    }
                }
            }
        }

        // the statement of an account does not ask once for every row
        $count = function () use ($people) {
            Cache::flush();
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->actingAs($people['tied']->fresh())->get('/auditor/ledger/1100?from=2026-11-01&to=2026-11-30')->assertOk();

            return count(DB::getQueryLog());
        };
        $few = $count();
        foreach (range(1, 5) as $n) {
            JournalService::post($this->company->id, '2026-11-02', "More {$n}", $lines, $this->invoiceIn($this->helio, $this->patient()), $this->helio->id);
        }
        $this->assertSame($few, $count());
    }

    public function test_payroll_commissions_equipment_and_loans_are_named_in_the_journal_and_link_only_where_the_person_may_go(): void
    {
        $lines = [['account' => '1100', 'debit' => 300, 'credit' => 0], ['account' => '3000', 'debit' => 0, 'credit' => 300]];
        $docs = [];
        foreach (['here' => $this->maadi, 'there' => $this->helio] as $where => $branch) {
            $rows = $this->fillBranch($branch);
            foreach ([\App\Models\CommissionStatement::class => 'commission', \App\Models\DoctorPayment::class => 'commission_payment', \App\Models\FixedAsset::class => 'asset', \App\Models\Loan::class => 'loan'] as $class => $kind) {
                $docs["{$where} {$kind}"] = [$kind, JournalService::post($this->company->id, '2026-11-02', $kind, $lines, $rows[$class] ?? $class::withoutGlobalScopes()->where('branch_id', $branch->id)->firstOrFail(), $branch->id)];
            }
        }
        $run = $this->row(\App\Models\DepreciationRun::class, ['month' => '2026-10', 'status' => 'posted', 'total' => 1]);
        $docs['group depreciation'] = ['depreciation', JournalService::post($this->company->id, '2026-11-02', 'Depreciation', $lines, $run)];

        foreach (['tied' => $this->pinned(UserRole::Accountant), 'free' => $this->makeUser(UserRole::Accountant, $this->company)] as $who => $user) {
            foreach ($docs as $what => [$kind, $entry]) {
                $source = $this->props($user, "/auditor/journal/{$entry->id}")['entry']['source'];
                $this->assertSame($kind, $source['kind'], "{$who} {$what}");
                $this->assertNotNull($source['number'], "{$who} {$what} has a number");
                $this->assertSame($who === 'free' || str_starts_with($what, 'here'), $source['url'] !== null, "{$who} {$what} link");
                if ($source['url'] !== null) {
                    $this->props($user, $source['url']);   // opens
                }
            }
        }
    }

    public function test_the_doctors_report_keeps_the_revenue_of_a_visiting_doctor_and_hides_their_commission(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $visiting = $theirs[User::class];
        $this->fillBranch($this->maadi);
        $this->invoiceIn($this->maadi, $this->patient(), 700, ['doctor_id' => $visiting->id]);
        \App\Models\CommissionStatement::withoutGlobalScopes()->where('user_id', $visiting->id)->update(['period_end' => '2026-11-02']);

        $blocks = collect($this->props($this->managerWithEverything(), '/reports/doctors')['report']['blocks']);
        $row = collect($blocks->firstWhere('key', 'doctor_table')['rows'])->firstWhere('id', $visiting->id);
        $this->assertNotNull($row, 'The doctor who earned money here is missing from the report.');
        $this->assertEquals([700, 0], [$row['revenue'], $row['commission']]);
        $this->assertEquals(1000, collect($blocks->firstWhere('key', 'doctor_table')['rows'])->sum('revenue'));
    }

    // ── the patient list and the patient file ────────────────────

    public function test_a_search_finds_patients_of_every_branch_with_the_name_of_the_branch(): void
    {
        $this->patient(['branch_id' => $this->maadi->id, 'name' => 'Mona Maadi']);
        $this->patient(['branch_id' => $this->helio->id, 'name' => 'Mona Helio']);
        $this->patient(['branch_id' => null, 'name' => 'Mona Nowhere']);
        $desk = $this->pinned(UserRole::Receptionist);

        $list = $this->props($desk, '/patients');
        $this->assertSame(['Mona Maadi'], array_column($list['patients']['data'], 'name'));
        $found = $this->props($desk, '/patients?q=Mona');
        $rows = collect($found['patients']['data'])->keyBy('name');
        $this->assertCount(3, $rows);
        $this->assertNull($rows['Mona Maadi']['elsewhere']);
        $this->assertSame('Heliopolis', $rows['Mona Helio']['elsewhere']['name']);
        $this->assertSame(['name' => null, 'name_ar' => null], $rows['Mona Nowhere']['elsewhere']);
        $this->assertSame([$list['counts'], $list['tiles']], [$found['counts'], $found['tiles']], 'The counters are of the branch, with or without a search.');

        // somebody who picked a branch in the switcher keeps the list they had
        $this->withSession(['branch_id' => $this->maadi->id]);
        $this->assertSame(['Mona Maadi'], array_column($this->props($this->owner(), '/patients?q=Mona')['patients']['data'], 'name'));
    }

    public function test_the_patient_file_shows_the_records_of_other_branches_with_the_name_of_the_branch(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $patient = $theirs[Patient::class];
        Appointment::withoutGlobalScopes()->update(['starts_at' => '2026-11-05 10:00', 'ends_at' => '2026-11-05 10:20']);
        $theirs[Invoice::class]->update(['paid_amount' => 100]);
        $cancelled = $this->invoiceIn($this->helio, $patient, 300, ['status' => 'cancelled']);
        $ours = $this->invoiceIn($this->maadi, $patient, 150);

        $p = $this->props($this->managerWithEverything(), "/patients/{$patient->id}");
        $rows = collect($p['invoices'])->keyBy('id');
        $this->assertTrue($p['show_due']);
        $this->assertSame('Heliopolis', $rows[$theirs[Invoice::class]->id]['elsewhere']['name']);
        $this->assertEquals(200, $rows[$theirs[Invoice::class]->id]['due']);
        $this->assertNull($rows[$cancelled->id]['due'], 'A cancelled invoice has nothing left to pay.');
        $this->assertNull($rows[$ours->id]['elsewhere']);
        foreach (['packages', 'tests', 'upcoming'] as $list) {
            $this->assertSame('Heliopolis', $p[$list][0]['elsewhere']['name'], $list);
        }
        $this->assertSame('Heliopolis', $p['history']['visits'][0]['elsewhere']['name']);

        $p = $this->props($this->owner(), "/patients/{$patient->id}");
        $this->assertFalse($p['show_due']);
        $this->assertSame([null], array_values(array_unique(array_column($p['invoices'], 'elsewhere'))));
    }

    // ── the money a patient left in another branch ───────────────

    public function test_the_patient_pays_in_one_branch_and_the_other_one_uses_it_on_its_invoice(): void
    {
        $patient = $this->patient(['branch_id' => $this->helio->id, 'name' => 'Hany Fawzy']);
        $invoice = $this->invoiceIn($this->helio, $patient, 300, ['paid_amount' => 100]);
        $cashier = $this->pinned(UserRole::Cashier, null, ['permissions' => ['patients', 'invoices', 'cashier']]);

        foreach ([$this->pinned(UserRole::Receptionist), $cashier] as $i => $person) {
            $this->actingAs($person);
            $this->openShift(0);
            $found = $this->props($person, '/patients?q=Hany')['patients']['data'];
            $file = $this->props($person, '/patients/'.$found[0]['id']);
            $row = collect($file['invoices'])->firstWhere('id', $invoice->id);
            $this->assertEquals([200, 'Heliopolis', true], [$row['due'], $row['elsewhere']['name'], $file['credit']['can_receive']]);

            Cache::flush();
            $this->actingAs($person)->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 100, 'reference' => "for T-{$i}"])->assertSessionHasNoErrors();
        }

        // Heliopolis sees that the money is there, where it came from, and uses it
        $there = $this->managerWithEverything($this->helio);
        $this->actingAs($there);
        $this->openShift(0);
        $listed = collect($this->props($there, '/invoices')['invoices']['data'])->firstWhere('id', $invoice->id);
        $this->assertEquals([200, 200], [$listed['due'], $listed['patient_credit']]);
        $sources = $this->props($there, "/invoices/{$invoice->id}")['billing']['credit_sources'];
        $this->assertSame([['for T-1', 'Maadi'], ['for T-0', 'Maadi']], array_map(fn ($s) => [$s['reference'], $s['branch']['name']], $sources['rows']));
        $this->pay($invoice, ['credit_amount' => 200])->assertSessionHasNoErrors();
        $this->assertEquals(0.0, $invoice->fresh()->due());
        $this->assertEquals(0.0, collect($this->props($there, '/invoices')['invoices']['data'])->firstWhere('id', $invoice->id)['patient_credit']);
    }

    public function test_an_old_advance_that_was_used_up_is_not_listed_beside_the_credit(): void
    {
        $patient = $this->patient();
        $base = ['patient_id' => $patient->id, 'currency' => 'EGP', 'method' => 'cash', 'cleared' => 0];
        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 500, 'reference' => 'old', 'paid_at' => '2026-10-01 10:00', 'branch_id' => $this->maadi->id]);
        $this->row(Payment::class, $base + ['type' => 'credit_applied', 'amount' => 500, 'paid_at' => '2026-10-02 10:00']);
        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 200, 'reference' => 'new', 'paid_at' => '2026-11-01 10:00', 'branch_id' => $this->helio->id]);

        $this->assertSame(['new'], array_column(PatientCredit::sources($patient->id)['rows'], 'reference'));
        $this->assertSame(['rows' => [], 'older' => 0], PatientCredit::sources($this->patient()->id));
    }

    public function test_the_credit_lists_what_was_used_so_the_bill_still_to_pay_is_known(): void
    {
        $patient = $this->patient();
        $first = $this->invoiceIn($this->helio, $patient, 200);
        $second = $this->invoiceIn($this->maadi, $patient, 300);
        $manager = $this->managerWithEverything();
        $this->actingAs($manager);
        $this->openShift(0);
        foreach ([[200, $first], [300, $second]] as [$amount, $invoice]) {
            Cache::flush();
            $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => $amount, 'reference' => $invoice->number])->assertSessionHasNoErrors();
            $this->travel(1)->minutes();
        }
        $this->pay($second, ['credit_amount' => 300])->assertSessionHasNoErrors();   // the newer money is used before the older

        $moves = $this->props($this->managerWithEverything($this->helio), "/invoices/{$first->id}")['billing']['credit_sources'];
        $this->assertEquals([['used', -300, $second->number, 'Maadi'], ['advance', 300, $second->number, 'Maadi'], ['advance', 200, $first->number, 'Maadi']],
            array_map(fn ($m) => [$m['kind'], $m['amount'], $m['reference'], $m['branch']['name']], $moves['rows']));
        $here = $this->props($manager, "/patients/{$patient->id}")['credit']['sources'];
        $this->assertSame([null, null], array_column($moves['rows'], 'id'));                       // the receipts are of the other branch: no link
        $this->assertSame(\App\Models\Payment::query()->where('type', 'advance')->latest('id')->pluck('id')->all(), array_column($here['rows'], 'id'));
        $plain = fn ($sources) => ['rows' => array_map(fn ($m) => array_diff_key($m, ['id' => 1]), $sources['rows'])] + $sources;
        $this->assertSame($plain($moves), $plain($here));
    }

    public function test_the_credit_moves_add_up_to_the_credit(): void
    {
        $patient = $this->patient();
        $base = ['patient_id' => $patient->id, 'currency' => 'EGP', 'method' => 'cash', 'cleared' => 0, 'branch_id' => $this->maadi->id];
        $invoice = $this->invoiceIn($this->maadi, $patient);
        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 70, 'reference' => 'before', 'paid_at' => '2026-10-01 10:00']);
        $this->row(Payment::class, $base + ['type' => 'credit_applied', 'amount' => 100, 'invoice_id' => $invoice->id, 'paid_at' => '2026-10-02 10:00']);
        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 30, 'reference' => 'before', 'paid_at' => '2026-10-02 10:00']);

        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 500, 'reference' => 'A', 'paid_at' => '2026-10-03 10:00']);
        $this->row(Payment::class, $base + ['type' => 'credit_applied', 'amount' => 200, 'invoice_id' => $invoice->id, 'paid_at' => '2026-10-04 10:00']);
        $this->row(Payment::class, $base + ['type' => 'refund', 'source' => 'credit', 'amount' => 50, 'paid_at' => '2026-10-05 10:00']);
        $this->row(Payment::class, $base + ['type' => 'refund', 'source' => 'invoice', 'amount' => 7, 'paid_at' => '2026-10-05 10:00']);
        $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 999, 'status' => 'voided', 'paid_at' => '2026-10-05 10:00']);
        $this->packageIn($this->maadi, $patient, $invoice, ['status' => 'cancelled', 'released' => 30, 'closed_at' => '2026-10-06 10:00']);
        $this->row(CreditNote::class, ['patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'credit_date' => '2026-10-07', 'reason' => 'x', 'settlement' => 'credit', 'refund_amount' => 20, 'created_at' => '2026-10-07 10:00']);

        $moves = PatientCredit::sources($patient->id);
        $this->assertSame([['credit_note', 20.0], ['package', 30.0], ['refund', -50.0], ['used', -200.0], ['advance', 500.0]], array_map(fn ($m) => [$m['kind'], $m['amount']], $moves['rows']));
        $this->assertSame([PatientCredit::balance($patient->id), 0], [array_sum(array_column($moves['rows'], 'amount')), $moves['older']]);
    }

    public function test_money_taken_and_used_in_one_second_is_listed_as_taken_first(): void
    {
        $base = ['patient_id' => $this->patient()->id, 'currency' => 'EGP', 'method' => 'cash', 'cleared' => 0];
        foreach ([['advance', 70, '2026-10-01 10:00'], ['credit_applied', 70, '2026-10-02 10:00'], ['advance', 30, '2026-10-02 10:00']] as [$type, $amount, $at]) {
            $this->row(Payment::class, $base + ['type' => $type, 'amount' => $amount, 'paid_at' => $at]);
        }

        // the use was written first, but the credit was not zero in between, so nothing is left out
        $this->assertSame([['used', -70.0], ['advance', 30.0], ['advance', 70.0]], array_map(fn ($m) => [$m['kind'], $m['amount']], PatientCredit::sources($base['patient_id'])['rows']));
    }

    public function test_a_long_history_of_credit_shows_the_latest_moves_and_says_how_many_are_older(): void
    {
        $patient = $this->patient();
        foreach (range(1, 13) as $n) {
            $this->row(Payment::class, ['patient_id' => $patient->id, 'currency' => 'EGP', 'method' => 'cash', 'cleared' => 0, 'type' => 'advance', 'amount' => 5, 'reference' => "R{$n}", 'paid_at' => sprintf('2026-10-%02d 10:00', $n)]);
        }

        $moves = PatientCredit::sources($patient->id);
        $this->assertSame([10, 'R13', 'R4', 3], [count($moves['rows']), $moves['rows'][0]['reference'], $moves['rows'][9]['reference'], $moves['older']]);
    }

    public function test_the_credit_of_a_page_of_patients_is_the_same_as_one_by_one(): void
    {
        $ids = [];
        foreach (range(1, 4) as $n) {
            $p = $this->patient();
            $ids[] = $p->id;
            $base = ['patient_id' => $p->id, 'currency' => 'EGP', 'method' => 'cash', 'cleared' => 0, 'paid_at' => now()];
            $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 100 * $n]);
            $this->row(Payment::class, $base + ['type' => 'advance', 'amount' => 999, 'status' => 'voided']);
            $this->row(Payment::class, $base + ['type' => 'credit_applied', 'amount' => 10]);
            $this->row(Payment::class, $base + ['type' => 'refund', 'source' => 'credit', 'amount' => 5]);
            $this->row(Payment::class, $base + ['type' => 'refund', 'source' => 'invoice', 'amount' => 7]);
            $invoice = $this->invoiceIn($this->maadi, $p);
            $this->row(CreditNote::class, ['patient_id' => $p->id, 'invoice_id' => $invoice->id, 'credit_date' => '2026-11-02', 'reason' => 'x', 'settlement' => 'credit', 'refund_amount' => 20]);
            $this->packageIn($this->maadi, $p, $invoice, ['status' => 'cancelled', 'released' => 30]);
        }
        $all = PatientCredit::balances($ids);
        foreach ($ids as $i => $id) {
            $this->assertSame(PatientCredit::balance($id), $all[$id]);
            $this->assertEquals(100 * ($i + 1) + 20 + 30 - 15, $all[$id]);
        }

        \Illuminate\Support\Facades\DB::enableQueryLog();
        PatientCredit::balances($ids);
        $this->assertLessThanOrEqual(4, count(\Illuminate\Support\Facades\DB::getQueryLog()));
        $this->assertSame([], PatientCredit::balances([]));
    }

    public function test_the_session_of_a_part_paid_package_waits_for_the_branch_that_sold_it(): void
    {
        $this->company->forceFill(['settings' => array_merge((array) $this->company->settings, ['packages_need_payment' => true])])->save();
        $patient = $this->patient();
        $invoice = $this->invoiceIn($this->helio, $patient, 1800, ['paid_amount' => 900]);
        $package = $this->packageIn($this->helio, $patient, $invoice, ['sessions_used' => 3]);
        $desk = $this->pinned(UserRole::Receptionist);
        $this->actingAs($desk);
        $this->openShift(0);
        $session = function () use ($desk, $package) {
            Cache::flush();

            return $this->actingAs($desk)->post("/packages/{$package->id}/sessions", ['performed_on' => '2026-11-02']);
        };

        $session()->assertSessionHasErrors(['package' => __('ui.bl_package_unpaid', ['allowed' => 3, 'total' => 6])]);
        $this->assertFalse($this->props($desk, "/packages/{$package->id}")['credit_waiting']);
        Cache::flush();
        $this->post("/patients/{$patient->id}/advances", ['method' => 'cash', 'amount' => 900])->assertSessionHasNoErrors();
        $session()->assertSessionHasErrors(['package' => __('ui.bl_package_unpaid_elsewhere', ['allowed' => 3, 'total' => 6])]);
        $this->assertTrue($this->props($desk, "/packages/{$package->id}")['credit_waiting'], 'The page has no session button now, so it has to say what is missing.');
        $this->assertFalse($this->props($this->managerWithEverything($this->helio), "/packages/{$package->id}")['credit_waiting']);

        $this->actingAs($this->managerWithEverything($this->helio));
        $this->openShift(0);
        $this->pay($invoice, ['credit_amount' => 900])->assertSessionHasNoErrors();
        $this->assertFalse($this->props($desk, "/packages/{$package->id}")['credit_waiting']);
        $session()->assertSessionHasNoErrors();
        $this->assertSame(4, $package->fresh()->sessions_used);
    }
}
