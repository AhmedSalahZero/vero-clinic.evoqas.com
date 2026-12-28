<?php

namespace Tests\Security;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Visit;
use App\Support\Navigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Medical data is the most sensitive thing in the app. Only roles with the "Clinical record" permission may see allergies,
 * conditions, notes, visits and documents - on the screen, by typing the address, or by downloading a file.
 */
#[Group('security')]
class MedicalPrivacySecurityTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ALLERGY-SECRET-QX77';

    private function stage(): array
    {
        $company = $this->makeCompany();
        $patient = Patient::factory()->create(['company_id' => $company->id, 'allergies' => self::SECRET, 'chronic_conditions' => 'CONDITION-SECRET-QX88']);
        $doctor = $this->makeUser(UserRole::Doctor, $company);
        $visit = Visit::create(['company_id' => $company->id, 'patient_id' => $patient->id, 'doctor_id' => $doctor->id, 'visit_date' => '2026-11-02', 'status' => 'open', 'chief_complaint' => 'COMPLAINT-SECRET-QX99']);

        return [$company, $patient, $doctor, $visit];
    }

    /** @return list<UserRole> */
    private function roles(): array
    {
        return array_values(array_filter(UserRole::cases(), fn (UserRole $r) => $r !== UserRole::SuperAdmin));
    }

    public function test_a_doctor_sees_the_clinical_record_so_the_checks_below_mean_something(): void
    {
        [, $patient, $doctor] = $this->stage();

        $this->actingAs($doctor)->get("/patients/{$patient->id}")->assertOk()->assertSee(self::SECRET, false);
    }

    public function test_roles_without_the_clinical_permission_never_receive_the_clinical_text(): void
    {
        [$company, $patient] = $this->stage();
        $leaks = [];

        foreach ($this->roles() as $role) {
            $user = $this->makeUser($role, $company);
            if (Navigation::can($user, 'clinical')) {
                continue;
            }
            foreach (["/patients/{$patient->id}", "/patients/{$patient->id}?tab=mh", "/patients/{$patient->id}?tab=doc", "/patients/{$patient->id}/edit", '/patients'] as $uri) {
                Cache::flush();
                $r = $this->actingAs($user)->get($uri);
                foreach (['ALLERGY-SECRET-QX77', 'CONDITION-SECRET-QX88'] as $secret) {
                    if (str_contains($r->getContent(), $secret)) {
                        $leaks[] = "{$role->value} received the medical text on {$uri}";
                    }
                }
            }
        }

        $this->assertSame([], $leaks, "\n[SEC-MEDICAL-VIEW · CRITICAL] Clinical text reached a role that must not see it:\n  ".implode("\n  ", $leaks)."\n");
    }

    public function test_the_visit_screen_and_its_actions_are_closed_to_roles_without_the_clinical_permission(): void
    {
        [$company, , , $visit] = $this->stage();
        $wrong = [];

        foreach ($this->roles() as $role) {
            $user = $this->makeUser($role, $company);
            if (Navigation::can($user, 'clinical')) {
                continue;
            }
            $calls = [
                ['get', "/visits/{$visit->id}"],
                ['patch', "/visits/{$visit->id}"],
                ['post', "/visits/{$visit->id}/vitals"],
                ['post', "/visits/{$visit->id}/diagnoses"],
                ['put', "/visits/{$visit->id}/prescriptions"],
                ['put', "/visits/{$visit->id}/services"],
                ['put', "/visits/{$visit->id}/orders"],
                ['post', "/visits/{$visit->id}/finish"],
                ['post', "/visits/{$visit->id}/reopen"],
            ];
            foreach ($calls as [$method, $uri]) {
                Cache::flush();
                $status = $this->actingAs($user)->{$method}($uri, [])->getStatusCode();
                if ($status !== 403) {
                    $wrong[] = "{$role->value}: ".strtoupper($method)." {$uri} answered {$status}, expected 403";
                }
            }
        }

        $this->assertSame([], $wrong, "\n[SEC-MEDICAL-VISIT · CRITICAL] A visit action is open to a role without the clinical permission:\n  ".implode("\n  ", $wrong)."\n");
    }

    public function test_patient_documents_can_only_be_downloaded_or_removed_with_the_clinical_permission(): void
    {
        Storage::fake('local');
        [$company, $patient] = $this->stage();
        $path = "companies/{$company->id}/patients/{$patient->id}/report.pdf";

        $wrong = [];
        foreach ($this->roles() as $role) {
            // a fresh document for every role, because the roles that may delete it do delete it
            Storage::disk('local')->put($path, 'secret report');
            $doc = PatientDocument::create(['company_id' => $company->id, 'patient_id' => $patient->id, 'name' => 'report.pdf', 'path' => $path, 'mime' => 'application/pdf', 'size' => 13, 'uploaded_by' => null]);

            $user = $this->makeUser($role, $company);
            $mayOpen = Navigation::can($user, 'clinical') && Navigation::allows($user, 'patients');

            Cache::flush();
            $down = $this->actingAs($user)->get("/patients/{$patient->id}/documents/{$doc->id}")->getStatusCode();
            Cache::flush();
            $del = $this->actingAs($user)->delete("/patients/{$patient->id}/documents/{$doc->id}")->getStatusCode();

            if (! $mayOpen && ($down !== 403 || $del !== 403)) {
                $wrong[] = "{$role->value}: download {$down}, delete {$del} (expected 403 for both)";
            }
            if ($mayOpen && $down === 403) {
                $wrong[] = "{$role->value}: refused the download, but has the clinical permission";
            }

            PatientDocument::withoutGlobalScopes()->where('patient_id', $patient->id)->delete();
        }

        $this->assertSame([], $wrong, "\n[SEC-MEDICAL-DOC · CRITICAL] A medical document is reachable by a role that must not touch it:\n  ".implode("\n  ", $wrong)."\n");
    }

    public function test_opening_a_patient_is_written_to_the_activity_record(): void
    {
        [, $patient, $doctor] = $this->stage();

        $this->actingAs($doctor)->get("/patients/{$patient->id}")->assertOk();

        $this->assertSame(1, \App\Models\AuditLog::withoutGlobalScopes()->where('event', 'patient.viewed')->where('subject_id', $patient->id)->where('user_id', $doctor->id)->count(), '[SEC-MEDICAL-LOG · HIGH] Opening a patient record was not logged.');
    }
}
