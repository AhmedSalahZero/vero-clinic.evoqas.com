<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Services\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function line(?int $companyId, string $event, string $text = 'something happened', array $extra = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'company_id' => $companyId, 'event' => $event, 'description' => $text, 'created_at' => now(),
        ], $extra));
    }

    public function test_owner_and_auditor_may_read_the_log_others_may_not(): void
    {
        $company = $this->makeCompany();

        foreach ([UserRole::Owner, UserRole::Auditor] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/audit-log')->assertOk()
                ->assertInertia(fn (Assert $p) => $p->component('Audit/Index')->where('platform', false));
        }
        foreach ([UserRole::Accountant, UserRole::Receptionist, UserRole::BranchManager] as $role) {
            $this->actingAs($this->makeUser($role, $company))->get('/audit-log')->assertForbidden();
        }
    }

    public function test_a_clinic_sees_only_its_own_lines(): void
    {
        $mine  = $this->makeCompany();
        $other = $this->makeCompany();
        $this->line($mine->id, 'user.invited', 'mine');
        $this->line($other->id, 'user.invited', 'theirs');
        $this->line(null, 'org.created', 'platform level');

        $this->actingAs($this->makeUser(UserRole::Owner, $mine))->get('/audit-log')
            ->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.description', 'mine'));
    }

    public function test_filters_narrow_by_event_person_and_date(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $this->line($company->id, 'user.invited', 'old invite', ['user_id' => $owner->id, 'created_at' => now()->subDays(10)]);
        $this->line($company->id, 'user.invited', 'new invite', ['user_id' => $owner->id]);
        $this->line($company->id, 'settings.updated', 'tax change');

        $this->actingAs($owner);

        $this->get('/audit-log?event=settings.updated')->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.description', 'tax change'));
        $this->get('/audit-log?user='.$owner->id)->assertInertia(fn (Assert $p) => $p->has('logs.data', 2));
        $this->get('/audit-log?from='.now()->subDays(2)->toDateString())->assertInertia(fn (Assert $p) => $p->has('logs.data', 2));
        $this->get('/audit-log?to='.now()->subDays(5)->toDateString())->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.description', 'old invite'));
    }

    public function test_newest_lines_come_first(): void
    {
        $company = $this->makeCompany();
        $this->line($company->id, 'user.invited', 'first', ['created_at' => now()->subHour()]);
        $this->line($company->id, 'user.invited', 'second');

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/audit-log')
            ->assertInertia(fn (Assert $p) => $p->where('logs.data.0.description', 'second'));
    }

    public function test_the_clinic_export_is_a_csv_of_its_own_lines_only(): void
    {
        $mine  = $this->makeCompany();
        $other = $this->makeCompany();
        $this->line($mine->id, 'user.invited', 'Invited Nadia');
        $this->line($other->id, 'user.invited', 'Secret of another clinic');

        $response = $this->actingAs($this->makeUser(UserRole::Auditor, $mine))->get('/audit-log/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Invited Nadia', $csv);
        $this->assertStringNotContainsString('Secret of another clinic', $csv);
    }

    public function test_the_log_has_no_way_to_edit_or_delete_a_line(): void
    {
        $company = $this->makeCompany();
        $line    = $this->line($company->id, 'user.invited');
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner);
        $this->patch('/audit-log/'.$line->id)->assertStatus(404);
        $this->delete('/audit-log/'.$line->id)->assertStatus(404);
        $this->assertDatabaseHas('audit_logs', ['id' => $line->id]);
    }

    public function test_recording_takes_the_signed_in_person_and_clinic(): void
    {
        $company = $this->makeCompany();
        $owner   = $this->makeUser(UserRole::Owner, $company);

        $this->actingAs($owner);
        Audit::record('settings.updated', 'Changed VAT', $company, ['vat' => 14]);

        $this->assertDatabaseHas('audit_logs', [
            'company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'settings.updated',
            'subject_type' => 'Company', 'subject_id' => $company->id,
        ]);
    }

    public function test_very_long_text_is_trimmed_to_fit(): void
    {
        // Text far longer than the column is trimmed rather than refused.
        Audit::record('settings.updated', str_repeat('x', 5000));
        $this->assertSame(500, mb_strlen(AuditLog::first()->description));
    }

    // ── platform ────────────────────────────────────────────────

    public function test_platform_activity_is_for_the_platform_owner_only(): void
    {
        $this->actingAs($this->makeUser(UserRole::Owner))->get('/platform/activity')->assertForbidden();
        $this->get('/platform/activity/export')->assertForbidden();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/activity')
            ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Audit/Index')->where('platform', true));
    }

    public function test_the_platform_owner_sees_every_clinic_and_can_filter_by_one(): void
    {
        $a = $this->makeCompany(['name' => 'Alpha']);
        $b = $this->makeCompany(['name' => 'Beta']);
        $this->line($a->id, 'user.invited', 'in alpha');
        $this->line($b->id, 'user.invited', 'in beta');
        $this->line(null, 'org.created', 'platform');

        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->get('/platform/activity')->assertInertia(fn (Assert $p) => $p->has('logs.data', 3));
        $this->get('/platform/activity?company='.$b->id)->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.description', 'in beta'));
    }

    public function test_creating_and_suspending_an_organization_is_recorded(): void
    {
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->post('/platform/organizations', [
            'name' => 'Recorded Clinic', 'max_users' => 3, 'price_per_user' => 100, 'subscription_ends_at' => now()->addMonth()->toDateString(), 'owner_name' => 'Dr Rec', 'owner_email' => 'rec@clinic.test',
            'owner_password' => 'Strong#Pass1', 'owner_password_confirmation' => 'Strong#Pass1',
        ])->assertSessionHasNoErrors();

        $company = \App\Models\Company::where('name', 'Recorded Clinic')->firstOrFail();
        $this->assertDatabaseHas('audit_logs', ['event' => 'org.created', 'company_id' => $company->id, 'user_id' => $super->id]);

        $this->patch("/platform/organizations/{$company->id}/toggle-active");
        $this->assertDatabaseHas('audit_logs', ['event' => 'org.suspended', 'company_id' => $company->id]);
    }

    public function test_every_event_has_a_label_in_both_languages(): void
    {
        $en = require base_path('lang/en/ui.php');
        $ar = require base_path('lang/ar/ui.php');

        foreach (AuditLog::EVENTS as $event) {
            $key = 'ev_'.str_replace('.', '_', $event);
            $this->assertArrayHasKey($key, $en, "English label missing for {$event}");
            $this->assertArrayHasKey($key, $ar, "Arabic label missing for {$event}");
        }
    }

    public function test_every_event_the_code_records_can_be_chosen_in_the_filter(): void
    {
        $names = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            // The first argument: "Audit::record('x.y'," or "Audit::record($a ? 'x.y' : 'x.z',".
            preg_match_all('/Audit::record\(((?:[^(),]|\([^()]*\))*),/', file_get_contents($file->getPathname()), $calls);
            foreach ($calls[1] as $first) {
                preg_match_all("/'([a-z_]+\\.[a-z_]+)'/", $first, $found);
                array_push($names, ...$found[1]);
            }
        }

        $this->assertGreaterThan(100, count(array_unique($names)), 'the search itself must work');
        $this->assertSame([], array_values(array_diff(array_unique($names), AuditLog::EVENTS)));
        foreach (['import.patients', 'import.services', 'subscription.renewed', 'subscription.changed'] as $built) {   // put together from parts
            $this->assertContains($built, AuditLog::EVENTS);
        }
        $this->assertSame(array_values(array_unique(AuditLog::EVENTS)), AuditLog::EVENTS);
    }

    public function test_the_filter_finds_payroll_and_export_lines(): void
    {
        $company = $this->makeCompany();
        $this->line($company->id, 'payroll.posted', 'December pay');
        $this->line($company->id, 'report.exported', 'A report');

        $this->actingAs($this->makeUser(UserRole::Owner, $company))->get('/audit-log?event=payroll.posted')
            ->assertInertia(fn (Assert $p) => $p->has('logs.data', 1)->where('logs.data.0.description', 'December pay'));
    }
}
