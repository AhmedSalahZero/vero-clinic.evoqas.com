<?php

namespace Tests\Unit;

use App\Support\InvestigationFlow;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** The path of a lab request and a scan, and who may do what, against tests/Fixtures/investigation_flow.json. No database. */
class InvestigationFlowTest extends TestCase
{
    public function test_the_paths_are_the_agreed_ones(): void
    {
        foreach (Fixtures::load('investigation_flow')['paths'] as $kind => $path) {
            $this->assertSame($path, InvestigationFlow::statuses($kind), $kind);
        }
    }

    public function test_each_step_leads_to_the_next_and_the_last_leads_nowhere(): void
    {
        foreach (Fixtures::load('investigation_flow')['next'] as [$kind, $from, $to]) {
            $this->assertSame($to, InvestigationFlow::next($kind, $from), "{$kind}: {$from} →");
        }
    }

    public function test_work_can_be_changed_until_the_last_step(): void
    {
        foreach (Fixtures::load('investigation_flow')['open'] as [$kind, $status, $open]) {
            $this->assertSame($open, InvestigationFlow::isOpen($kind, $status), "{$kind} {$status}");
        }
    }

    public function test_a_correction_goes_back_to_the_middle_step(): void
    {
        foreach (Fixtures::load('investigation_flow')['reopened'] as $kind => $status) {
            $this->assertSame($status, InvestigationFlow::reopenedStatus($kind), $kind);
        }
    }

    public function test_who_may_do_what_follows_the_sheet(): void
    {
        $sheet = Fixtures::load('investigation_flow');

        foreach ($sheet['may_write'] as $role => $may) {
            $this->assertSame($may, InvestigationFlow::mayWrite($role), "write: {$role}");
        }
        foreach ($sheet['may_start'] as $role => $may) {
            $this->assertSame($may, InvestigationFlow::mayStart($role), "start: {$role}");
        }
        foreach ($sheet['may_edit_tests'] as $role => $may) {
            $this->assertSame($may, InvestigationFlow::mayEditTests($role), "edit tests: {$role}");
        }
    }

    public function test_every_clinic_role_is_on_the_sheet(): void
    {
        $roles = \App\Enums\UserRole::clinicRoles();

        foreach (['may_write', 'may_start', 'may_edit_tests'] as $key) {
            $this->assertEqualsCanonicalizing($roles, array_keys(Fixtures::load('investigation_flow')[$key]), "{$key} must name every role");
        }
    }
}
