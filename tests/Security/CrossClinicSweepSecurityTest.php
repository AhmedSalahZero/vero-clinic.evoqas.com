<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Company;
use App\Models\Employee;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Reflector;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BillsPatients;
use Tests\Concerns\MakesInvestigations;
use Tests\TestCase;

/**
 * THE BIG ONE. A rival clinic is filled with real records (patients, invoices, payments, shifts, visits, lab requests, insurers,
 * staff, suppliers ...). Then a person of ANOTHER clinic walks through EVERY address of the app that carries a record number,
 * with every verb (open, change, delete, pay, cancel ...), using the rival's real record numbers.
 * The only acceptable answers are 403 (refused) or 404 (does not exist for you). Anything else is a leak between clinics.
 *
 * It is generic: a new screen added tomorrow is tested tomorrow, with no new test written.
 */
#[Group('security')]
class CrossClinicSweepSecurityTest extends TestCase
{
    use RefreshDatabase, BillsPatients, MakesInvestigations;

    /** what could not be built for the rival, so the report can say so */
    private array $notBuilt = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startBilling();
    }

    protected function tearDown(): void
    {
        $this->stopBilling();
        parent::tearDown();
    }

    private function attempt(string $what, callable $make): void
    {
        try {
            $make();
        } catch (\Throwable $e) {
            $this->notBuilt[] = $what.' ('.class_basename($e).')';
        }
    }

    /** Fill the rival clinic ($this->company) with as many kinds of record as the test helpers can make. */
    private function fillTheRival(): void
    {
        $owner = $this->signIn(UserRole::Owner);
        $doctor = $this->makeUser(UserRole::Doctor, $this->company);
        $patient = $this->patient();
        $service = $this->service(500);
        $invoice = null;

        $this->attempt('cashier shift', fn () => $this->openShift(0));
        $this->attempt('invoice', function () use (&$invoice, $service, $patient) {
            $invoice = $this->issuedInvoice([[$service, 1]], [], $patient);
        });
        $this->attempt('payment', fn () => $invoice ? $this->pay($invoice, ['method' => 'cash', 'amount' => 100]) : null);
        $this->attempt('second invoice (draft)', function () use ($patient) {
            $this->post('/invoices', ['patient_id' => $patient->id]);
        });
        $this->attempt('insurer and contract', fn () => $this->insurer('Rival Care'));
        $this->attempt('appointment', fn () => Appointment::factory()->create(['company_id' => $this->company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id]));
        $this->attempt('visit', fn () => $this->openVisit($doctor, $patient));
        $this->attempt('lab request', function () use ($patient) {
            $this->walkIn($this->labTest(), $patient);
        });
        $this->attempt('supplier', fn () => $this->supplier('Rival Supplies'));
        $this->attempt('employee', function () {
            Employee::withoutGlobalScopes()->create([
                'company_id' => $this->company->id, 'seq' => 1, 'code' => 'EMP-0001', 'name' => 'Rival Employee', 'job_title' => 'Nurse',
                'department' => 'medical', 'join_date' => '2026-01-01', 'basic_salary' => 9000, 'status' => 'active',
            ]);
        });

        $this->assertNotNull($owner);
    }

    /** The rival's first real record of a model, or null if the rival has none. */
    private function rivalRow(string $class, Company $rival)
    {
        if ($class === Company::class) {
            return $rival;
        }

        $model = new $class();
        if (! Schema::hasColumn($model->getTable(), 'company_id')) {
            return null;
        }

        return $class::withoutGlobalScopes()->where('company_id', $rival->id)->first();
    }

    public function test_no_address_with_a_record_number_leaks_or_changes_another_clinics_record(): void
    {
        $rival = $this->company;
        $this->fillTheRival();

        $mine = $this->makeCompany(['name' => 'Clinic A']);
        $team = [];
        foreach ([UserRole::Owner, UserRole::Accountant, UserRole::Receptionist] as $role) {
            $team[$role->value] = $this->makeUser($role, $mine);
        }

        $leaks = [];
        $swept = 0;
        $kinds = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('member', $route->gatherMiddleware(), true) || $route->parameterNames() === []) {
                continue;
            }

            $values = [];
            $modelParams = $route->signatureParameters(['subClass' => UrlRoutable::class]);
            if (count($modelParams) !== count($route->parameterNames())) {
                continue;   // an address with a word in it (like {type} or {tab}) rather than a record number
            }
            foreach ($modelParams as $p) {
                $class = Reflector::getParameterClassName($p);
                $row = $class ? $this->rivalRow($class, $rival) : null;
                if (! $row) {
                    continue 2;
                }
                $values[$p->getName()] = $row->getRouteKey();
                $kinds[$class] = true;
            }

            $uri = '/'.ltrim(preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) ($values[$m[1]] ?? '0'), $route->uri()), '/');
            $verbs = array_values(array_diff($route->methods(), ['HEAD', 'OPTIONS']));
            $method = $verbs[0] ?? 'GET';

            foreach ($team as $roleName => $user) {
                Cache::flush();
                $status = $this->actingAs($user)->call($method, $uri)->getStatusCode();
                $swept++;

                if (! in_array($status, [403, 404], true)) {
                    $leaks[] = "{$roleName} of Clinic A: {$method} {$uri}  →  answer {$status} (expected 403 or 404)";
                }
            }
        }

        $report = "\n[SEC-CROSS-CLINIC · CRITICAL] A person of one clinic reached a record of another clinic:\n  ".implode("\n  ", array_slice($leaks, 0, 30))
            .($leaks ? "\n  HOW TO FIX: find the controller of that address and make it load the record through the clinic-scoped model (never withoutGlobalScopes), or check company_id before using it.\n" : '');

        $this->assertSame([], $leaks, $report);

        // the sweep must really have swept something, or it proves nothing
        $this->assertGreaterThanOrEqual(30, $swept, "The sweep only reached {$swept} address checks across ".count($kinds).' kinds of record. Could not build for the rival: '.implode(', ', $this->notBuilt));
        $this->assertGreaterThanOrEqual(5, count($kinds), 'Too few kinds of record were found for the rival clinic. Could not build: '.implode(', ', $this->notBuilt));
    }
}
