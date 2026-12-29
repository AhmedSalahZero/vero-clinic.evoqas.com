<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\CashierShift;
use App\Models\Company;
use App\Models\Insurer;
use App\Models\InsurerContract;
use App\Models\Package;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Service;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Reflector;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\FillsBranches;
use Tests\TestCase;

/**
 * One clinic group, two branches, one record of every kind in each. Somebody who works in Maadi walks through every address that
 * carries a record number, with the numbers of Heliopolis. The answer has to be 403 or 404, except for the addresses listed
 * below with the reason. An address with a kind of record nobody has classified fails the test, so a new screen cannot be missed.
 */
#[Group('security')]
class BranchSweepSecurityTest extends TestCase
{
    use RefreshDatabase, BillsPatients, FillsBranches;

    /** Records the whole clinic group shares, or that belong to screens only the owner and the accountant have. */
    private const SHARED = [
        Patient::class, PatientDocument::class,                                       // the patient file is shared (scope O-3)
        Service::class, Insurer::class, InsurerContract::class, Package::class, Supplier::class,   // price list, contracts, templates, supplier names
        Company::class, Branch::class,                                                // administration
        \App\Models\DoctorLeave::class,                                               // the users screen, admin only
        \App\Models\PayrollRun::class, \App\Models\PayrollLine::class, \App\Models\PayrollPayment::class,   // the books of the group
        \App\Models\TaxPayment::class, \App\Models\StatementIssue::class, \App\Models\JournalEntry::class,
        \App\Models\AdjustmentEntry::class, \App\Models\AdjustmentAttachment::class, \App\Models\OpeningBalance::class,
        \App\Models\DepreciationRun::class,                                           // has its own test: closed to a pinned person
    ];

    /** Addresses that may answer for a record of another branch, by route name, with the reason. */
    private const ALLOWED = [
        'visits.show' => 'a visit of another branch is read only for whoever has the clinical record',
        'visits.printed' => 'printing a prescription only writes a line in the activity log',
        'investigations.show' => 'a result of another branch is read only for whoever has the clinical record',
        'investigations.report' => 'the same result, printed',
        'investigations.files.download' => 'a file of the same result',
        'packages.show' => 'opened from the patient file',
        'packages.session' => 'a patient may take a session of the package in any branch',
    ];

    /** Addresses whose value is a word, a number of an account or a step, and not a record of a branch. */
    private const NOT_RECORDS = [
        'm/{module}' => 'the name of a screen',
        'imports/{type}' => 'the kind of file', 'imports/{type}/template' => 'the kind of file', 'imports/{type}/preview' => 'the kind of file', 'imports/{type}/commit' => 'the kind of file',
        'reports/{tab}' => 'the name of a report',
        'auditor/ledger/{code}' => 'an account of the books of the group',
        'setup/step/{step}' => 'a step of the first set-up',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->startBranches();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    /** Every address whose records we can fill in: [route, method, uri]. */
    private function addresses(array $rows): array
    {
        $out = [];
        $unknown = [];

        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if ($route->parameterNames() === [] || ! array_intersect(['auth', 'member'], $middleware)) {
                continue;
            }
            $params = $route->signatureParameters(['subClass' => UrlRoutable::class]);
            if (! in_array('member', $middleware, true)) {
                $records = array_diff(array_map(fn ($p) => Reflector::getParameterClassName($p), $params), self::SHARED, [User::class]);
                if ($records && ! in_array('admin', $middleware, true)) {   // the pages of the platform owner have their own guard
                    $unknown[] = $route->uri().' (open to anybody who is signed in, outside the group of the clinic)';
                }

                continue;
            }
            if (count($params) !== count($route->parameterNames())) {
                if (! isset(self::NOT_RECORDS[$route->uri()])) {
                    $unknown[] = $route->uri().' (a value that is not a record)';
                }

                continue;
            }

            $types = [];
            foreach ($params as $p) {
                $types[$p->getName()] = Reflector::getParameterClassName($p);
            }
            if (in_array(User::class, $types, true) && ! str_starts_with($route->uri(), 'doctors/') && array_diff($types, self::SHARED, [User::class]) === []) {
                continue;   // the users screen, admin only
            }
            if (array_diff($types, self::SHARED) === []) {
                continue;
            }
            // one record of a branch is enough to try the address, also when the other one is shared
            $missing = array_filter($types, fn ($class) => ! isset($rows[$class]));
            if ($missing) {
                $unknown[] = $route->uri().' ('.implode(', ', array_map('class_basename', $missing)).')';

                continue;
            }
            $values = array_map(fn ($class) => $rows[$class]->getRouteKey(), $types);

            $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $values[$m[1]], $route->uri());
            $out[] = [$route->getName(), array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']))[0], $uri];
        }

        $this->assertSame([], $unknown, "These addresses carry a kind of record this test does not know. Add one to fillBranch(), or to SHARED with the reason:\n  ".implode("\n  ", $unknown));
        $this->assertGreaterThanOrEqual(60, count($out), 'The sweep found too few addresses to prove anything.');

        return $out;
    }

    /** The answer of one address, with everything it changed taken back. */
    private function answer(User $user, string $method, string $uri): int
    {
        Cache::flush();
        Storage::disk('local')->put(self::FILE, 'x');
        DB::beginTransaction();
        try {
            return $this->actingAs($user->fresh())->call($method, $uri)->getStatusCode();
        } finally {
            DB::rollBack();
        }
    }

    public function test_nobody_reaches_a_record_of_another_branch_by_its_address(): void
    {
        $theirs = $this->fillBranch($this->helio);
        $people = ['manager with every screen' => $this->managerWithEverything()];
        foreach ([UserRole::Cashier, UserRole::Receptionist, UserRole::Nurse, UserRole::LabTech, UserRole::Doctor] as $role) {
            $people[$role->value] = $this->pinned($role);
        }

        $leaks = [];
        foreach ($this->addresses($theirs) as [$name, $method, $uri]) {
            if (isset(self::ALLOWED[$name])) {
                continue;
            }
            foreach ($people as $who => $user) {
                $status = $this->answer($user, $method, $uri);
                if (! in_array($status, [403, 404], true)) {
                    $leaks[] = "{$who}: {$method} {$uri} → {$status}";
                }
            }
        }

        $this->assertSame([], $leaks, "\n[SEC-BRANCH-ADDRESS · HIGH] A person of one branch reached a record of another branch:\n  ".implode("\n  ", $leaks));
    }

    public function test_the_same_addresses_still_answer_for_the_persons_own_branch(): void
    {
        $mine = $this->fillBranch($this->maadi);
        $manager = $this->managerWithEverything();

        $closed = [];
        foreach ($this->addresses($mine) as [$name, $method, $uri]) {
            $status = $this->answer($manager, $method, $uri);
            if (in_array($status, [404, 500], true)) {
                $closed[] = "{$method} {$uri} → {$status}";
            }
        }

        $this->assertSame([], $closed, "A manager can no longer open records of their own branch:\n  ".implode("\n  ", $closed));
    }

    public function test_the_same_addresses_still_answer_for_somebody_who_is_not_pinned(): void
    {
        $rows = $this->fillBranch($this->helio);
        $owner = $this->makeUser(UserRole::Owner, $this->company);

        foreach (['all branches' => 0, 'maadi picked in the switcher' => $this->maadi->id] as $what => $picked) {
            $closed = [];
            foreach ($this->addresses($rows) as [$name, $method, $uri]) {
                $this->withSession(['branch_id' => $picked]);
                $status = $this->answer($owner, $method, $uri);
                if (in_array($status, [404, 500], true)) {
                    $closed[] = "{$method} {$uri} → {$status}";
                }
            }
            $this->assertSame([], $closed, "The owner ({$what}) lost records:\n  ".implode("\n  ", $closed));
        }
    }

    public function test_a_clinic_with_one_branch_is_not_locked_at_all(): void
    {
        // the only branch is Maadi, and the records were made before branches were used
        Branch::withoutGlobalScopes()->whereKey($this->helio->id)->delete();
        $rows = $this->fillBranch($this->maadi);
        foreach ($rows as $row) {
            if (! $row instanceof User && array_key_exists('branch_id', $row->getAttributes())) {
                $row->forceFill(['branch_id' => null])->save();
            }
        }
        User::withoutGlobalScopes()->whereKey($rows[User::class]->id)->update(['branch_id' => null]);
        $manager = $this->managerWithEverything();

        $closed = [];
        foreach ($this->addresses($rows) as [$name, $method, $uri]) {
            $status = $this->answer($manager, $method, $uri);
            if ($status === 404) {
                $closed[] = "{$method} {$uri} → {$status}";
            }
        }
        $this->assertSame([], $closed, implode("\n  ", $closed));
    }

    public function test_depreciation_runs_for_the_whole_group_so_a_pinned_person_cannot_touch_it(): void
    {
        $run = $this->row(\App\Models\DepreciationRun::class, ['month' => '2026-10', 'status' => 'posted', 'total' => 100]);

        $this->actingAs($this->managerWithEverything());
        $this->post('/assets/depreciation', ['month' => '2026-10'])->assertForbidden();
        $this->post("/assets/depreciation/{$run->id}/cancel", ['reason' => 'x'])->assertForbidden();

        $this->actingAs($this->makeUser(UserRole::Owner, $this->company));
        Cache::flush();
        $this->assertNotSame(403, $this->post('/assets/depreciation', ['month' => '2026-10'])->getStatusCode());
    }

    public function test_the_open_shift_moves_with_the_cashier_until_they_close_it(): void
    {
        $cashier = $this->pinned(UserRole::Cashier, $this->helio);
        $this->actingAs($cashier);
        $shift = $this->openShift(0);
        $cashier->update(['branch_id' => $this->maadi->id]);

        Cache::flush();
        $this->actingAs($cashier->fresh())->post("/cashier/shifts/{$shift->id}/close", ['counted_cash' => 0])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('closed', CashierShift::withoutGlobalScopes()->findOrFail($shift->id)->status);
    }
}
