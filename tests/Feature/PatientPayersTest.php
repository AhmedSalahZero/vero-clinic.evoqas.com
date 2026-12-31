<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Insurer;
use App\Models\Patient;
use App\Models\PatientPayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Who pays changes over time (self-pay → insurance …) and every period is kept. */
class PatientPayersTest extends TestCase
{
    use RefreshDatabase;

    /** The organization the test is working in (the last one made). */
    private \App\Models\Company $co;

    private function company(): \App\Models\Company
    {
        return $this->co = $this->makeCompany(['features' => ['insurance' => true]]);
    }

    /** An insurer of the current organization, made once per name. Acme is a corporate client. */
    private function insurer(string $name = 'MedNet'): Insurer
    {
        return Insurer::withoutGlobalScopes()->firstOrCreate(['company_id' => $this->co->id, 'name' => $name], ['type' => $name === 'Acme' ? 'corporate' : 'insurance', 'credit_terms_days' => 30, 'is_active' => true]);
    }

    /** A self-pay patient registered `$days` days ago, with her first payer line. */
    private function registered($company, int $days = 400): Patient
    {
        $p = Patient::factory()->create(['company_id' => $company->id, 'payer_type' => 'cash', 'created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)]);
        PatientPayer::create(['company_id' => $company->id, 'patient_id' => $p->id, 'payer_type' => 'cash', 'starts_on' => now()->subDays($days)->toDateString()]);

        return $p;
    }

    private function insurance(array $over = []): array
    {
        return array_merge(['payer_type' => 'insurance', 'insurer_id' => $this->insurer('MedNet')->id, 'member_number' => 'MN-1', 'card_expiry' => now()->addYear()->toDateString(), 'starts_on' => now()->toDateString()], $over);
    }

    public function test_registration_writes_the_first_line_of_the_history(): void
    {
        $company = $this->company();

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->post('/patients', [
            'name' => 'Salma', 'gender' => 'F', 'phone' => '0100 123 4567', 'payer_type' => 'insurance', 'insurer_id' => $this->insurer('MedNet')->id, 'member_number' => 'MN-9',
        ])->assertSessionHasNoErrors();

        $p = Patient::firstOrFail();
        $line = PatientPayer::where('patient_id', $p->id)->firstOrFail();
        $this->assertSame('insurance', $line->payer_type);
        $this->assertSame('MedNet', $line->insurer_name);
        $this->assertNull($line->ends_on);
        $this->assertSame(now()->toDateString(), $line->starts_on->toDateString());
    }

    public function test_changing_the_payer_keeps_the_old_period_and_starts_a_new_one(): void
    {
        $company = $this->company();
        $p = $this->registered($company);
        $desk = $this->makeUser(UserRole::Receptionist, $company);
        $start = now()->subDays(10)->toDateString();

        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => $start, 'note' => 'New job']))->assertSessionHasNoErrors()->assertRedirect("/patients/{$p->id}");

        $rows = PatientPayer::where('patient_id', $p->id)->orderBy('starts_on')->get();
        $this->assertCount(2, $rows);

        $this->assertSame('cash', $rows[0]->payer_type);
        $this->assertSame(now()->subDays(11)->toDateString(), $rows[0]->ends_on->toDateString(), 'the old period ends the day before');

        $this->assertSame('insurance', $rows[1]->payer_type);
        $this->assertSame($start, $rows[1]->starts_on->toDateString());
        $this->assertNull($rows[1]->ends_on);
        $this->assertSame($desk->id, $rows[1]->changed_by);
        $this->assertSame('New job', $rows[1]->note);

        // the patient row carries the CURRENT payer, for the list and its filters
        $this->assertSame('insurance', $p->fresh()->payer_type);
        $this->assertSame('MedNet', $p->fresh()->insurer_name);
        $this->assertDatabaseHas('audit_logs', ['event' => 'patient.payer_changed', 'subject_id' => $p->id]);
    }

    public function test_who_was_paying_on_a_given_day_can_be_asked(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 400);

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(30)->toDateString()]));

        $this->assertSame('cash', $p->payerOn(now()->subDays(100))->payer_type, 'a year ago she paid herself');
        $this->assertSame('cash', $p->payerOn(now()->subDays(31))->payer_type, 'the day before the change');
        $this->assertSame('insurance', $p->payerOn(now()->subDays(30))->payer_type, 'the day of the change');
        $this->assertSame('insurance', $p->payerOn(now())->payer_type);
        $this->assertNull($p->payerOn(now()->subDays(500)), 'before she was registered');
    }

    public function test_the_profile_lists_every_period_with_the_current_one_marked(): void
    {
        $company = $this->company();
        $p = $this->registered($company);
        $desk = $this->makeUser(UserRole::Receptionist, $company);
        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(5)->toDateString()]));

        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page
            ->has('payers', 2)->where('payers.0.payer_type', 'insurance')->where('payers.0.current', true)
            ->where('payers.1.payer_type', 'cash')->where('payers.1.current', false)->where('payers.1.ends_on', now()->subDays(6)->toDateString())
            ->where('can_change_payer', true));
    }

    public function test_a_change_on_the_same_day_or_a_stated_correction_fixes_the_current_period_without_a_new_line(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 0);                       // registered today, self-pay
        $desk = $this->makeUser(UserRole::Receptionist, $company);

        // The front desk notices at once: same day → just a fix.
        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance())->assertSessionHasNoErrors();
        $this->assertSame(1, PatientPayer::where('patient_id', $p->id)->count());
        $this->assertSame('insurance', PatientPayer::where('patient_id', $p->id)->first()->payer_type);

        // Asking for exactly what is already true changes nothing and says so.
        $old = $this->registered($company, 200);
        $this->post("/patients/{$old->id}/payer", ['payer_type' => 'cash', 'starts_on' => now()->toDateString(), 'correction' => true])->assertSessionHasErrors('payer_type');
        $this->assertSame(1, PatientPayer::where('patient_id', $old->id)->count(), 'nothing was written');
    }

    public function test_a_correction_changes_the_period_in_place(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 100);
        $desk = $this->makeUser(UserRole::Receptionist, $company);
        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(50)->toDateString(), 'member_number' => 'MN-TYPO']));

        $this->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->toDateString(), 'member_number' => 'MN-RIGHT', 'correction' => true]))->assertSessionHasNoErrors();

        $this->assertSame(2, PatientPayer::where('patient_id', $p->id)->count());
        $this->assertSame('MN-RIGHT', PatientPayer::where('patient_id', $p->id)->whereNull('ends_on')->first()->member_number);
        $this->assertSame('MN-RIGHT', $p->fresh()->member_number);
    }

    public function test_the_date_rules(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 100);
        $desk = $this->makeUser(UserRole::Receptionist, $company);
        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(40)->toDateString()]));

        $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $this->insurer('Acme')->id, 'starts_on' => now()->addDay()->toDateString()]))->assertSessionHasErrors('starts_on');
        $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $this->insurer('Acme')->id, 'starts_on' => now()->subDays(60)->toDateString()]))->assertSessionHasErrors('starts_on');
        $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $this->insurer('Acme')->id, 'starts_on' => '']))->assertSessionHasErrors('starts_on');

        $this->assertSame(2, PatientPayer::where('patient_id', $p->id)->count(), 'nothing was written');
    }

    public function test_an_insurer_is_needed_and_a_change_to_nothing_is_refused(): void
    {
        $company = $this->company();
        $p = $this->registered($company);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));

        $this->post("/patients/{$p->id}/payer", ['payer_type' => 'insurance', 'starts_on' => now()->toDateString()])->assertSessionHasErrors('insurer_id');
        $this->post("/patients/{$p->id}/payer", ['payer_type' => 'cash', 'starts_on' => now()->toDateString()])->assertSessionHasErrors('payer_type');
        $this->assertSame(1, PatientPayer::where('patient_id', $p->id)->count());
    }

    public function test_going_back_to_self_pay_clears_the_insurer_and_keeps_the_insured_period(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 300);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(100)->toDateString()]));
        $this->post("/patients/{$p->id}/payer", ['payer_type' => 'cash', 'insurer_id' => $this->insurer('Ignored')->id, 'starts_on' => now()->subDays(10)->toDateString()])->assertSessionHasNoErrors();

        $this->assertCount(3, PatientPayer::where('patient_id', $p->id)->get());
        $this->assertNull($p->fresh()->insurer_name);
        $this->assertNull($p->fresh()->insurer_id);
        $insured = PatientPayer::where('patient_id', $p->id)->where('payer_type', 'insurance')->firstOrFail();
        $this->assertSame('MedNet', $insured->insurer_name, 'the old insured period still says who insured her');
        $this->assertSame(now()->subDays(11)->toDateString(), $insured->ends_on->toDateString());
    }

    public function test_who_may_change_the_payer(): void
    {
        $company = $this->company();
        $p = $this->registered($company);

        foreach ([UserRole::Owner, UserRole::BranchManager, UserRole::Receptionist] as $role) {
            $this->actingAs($this->makeUser($role, $company))->post("/patients/{$p->id}/payer", $this->insurance(['member_number' => 'M-'.$role->value]))->assertSessionHasNoErrors();
        }
        foreach ([UserRole::Doctor, UserRole::Nurse] as $role) {
            $this->actingAs($this->makeUser($role, $company))->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $this->insurer('Acme')->id]))->assertForbidden();
        }
        $this->actingAs($this->makeUser(UserRole::Nurse, $company, ['permissions' => ['patients', 'payer']]))
            ->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $this->insurer('Acme')->id]))->assertSessionHasNoErrors();
    }

    public function test_the_profile_shows_the_button_only_to_those_who_may_use_it(): void
    {
        $company = $this->company();
        $p = $this->registered($company);

        $this->actingAs($this->makeUser(UserRole::Doctor, $company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('can_change_payer', false)->has('payers', 1));
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('can_change_payer', true));
    }

    public function test_without_the_insurance_module_there_is_no_payer_to_change(): void
    {
        $company = $this->co = $this->makeCompany(['features' => ['insurance' => false]]);
        $p = $this->registered($company);
        $desk = $this->makeUser(UserRole::Receptionist, $company);

        $this->actingAs($desk)->post("/patients/{$p->id}/payer", $this->insurance())->assertForbidden();
        $this->get("/patients/{$p->id}")->assertInertia(fn (Assert $page) => $page->where('can_change_payer', false)->where('insurance_on', false));
    }

    public function test_another_organizations_patient_cannot_be_reached(): void
    {
        $theirs = $this->registered($this->company());
        $this->actingAs($this->makeUser(UserRole::Owner, $this->company()))->post("/patients/{$theirs->id}/payer", $this->insurance())->assertNotFound();
    }

    public function test_a_patient_with_no_history_line_still_shows_the_current_payer(): void
    {
        $company = $this->company();
        $p = Patient::factory()->create(['company_id' => $company->id]);   // an old record, before histories existed

        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->get("/patients/{$p->id}")
            ->assertInertia(fn (Assert $page) => $page->has('payers', 1)->where('payers.0.current', true)->where('payers.0.payer_type', 'cash'));
    }

    public function test_the_new_permission_can_be_ticked_and_starts_with_the_right_roles(): void
    {
        $this->assertContains('payer', \App\Support\Navigation::defaultsFor('receptionist'));
        $this->assertContains('payer', \App\Support\Navigation::defaultsFor('branch_manager'));
        $this->assertNotContains('payer', \App\Support\Navigation::defaultsFor('doctor'));

        $owner = $this->makeUser(UserRole::Owner);
        $this->actingAs($owner)->post('/users', [
            'name' => 'Cashier Hany', 'email' => 'hany@clinic.test', 'role' => 'cashier', 'language' => 'en',
            'password' => 'Strong#Pass1', 'password_confirmation' => 'Strong#Pass1', 'permissions' => ['patients', 'payer'],
        ])->assertSessionHasNoErrors();
    }

    public function test_the_company_has_to_be_of_the_kind_that_pays(): void
    {
        $company = $this->company();
        $p = $this->registered($company);
        $nile = $this->insurer('Nile Engineering');
        $nile->update(['type' => 'corporate']);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company));
        $new = fn (string $type, Insurer $i) => ['name' => 'Salma', 'gender' => 'F', 'phone' => '0100 123 4567', 'payer_type' => $type, 'insurer_id' => $i->id];

        foreach ([['insurance', $nile], ['corporate', $this->insurer('MedNet')]] as [$type, $wrong]) {
            $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => $type, 'insurer_id' => $wrong->id]))->assertSessionHasErrors('insurer_id');
            $this->post('/patients', $new($type, $wrong))->assertSessionHasErrors('insurer_id');
        }
        $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'corporate', 'insurer_id' => $nile->id]))->assertSessionHasNoErrors();
        $this->post('/patients', $new('corporate', $nile))->assertSessionHasNoErrors();
        $this->assertSame(2, Patient::where('payer_type', 'corporate')->count());
    }

    /** Pharaonic Medical Care is switched off. The window still sends the company it no longer shows. */
    public function test_a_patient_of_a_switched_off_insurer_can_pay_himself_and_have_his_details_edited(): void
    {
        $company = $this->company();
        $p = $this->registered($company, 100);
        $this->actingAs($this->makeUser(UserRole::Receptionist, $company))->post("/patients/{$p->id}/payer", $this->insurance(['starts_on' => now()->subDays(50)->toDateString()]));
        $mednet = $this->insurer('MedNet');
        $mednet->update(['is_active' => false]);

        $this->patch("/patients/{$p->id}", ['name' => 'Tamer Zaki', 'gender' => 'M', 'phone' => '0122 333 4444', 'payer_type' => 'insurance', 'insurer_id' => $mednet->id, 'member_number' => 'MN-1', 'card_expiry' => 'soon'])->assertSessionHasNoErrors();
        $this->assertSame(['0122 333 4444', $mednet->id, 'insurance'], array_values($p->fresh()->only(['phone', 'insurer_id', 'payer_type'])));

        $this->post("/patients/{$p->id}/payer", $this->insurance(['member_number' => 'MN-2']))->assertSessionHasErrors('insurer_id');
        $this->post("/patients/{$p->id}/payer", $this->insurance(['payer_type' => 'cash']))->assertSessionHasNoErrors();
        $this->assertSame(['cash', null, null], array_values($p->fresh()->only(['payer_type', 'insurer_id', 'member_number'])));
        $this->assertSame(now()->subDay()->toDateString(), PatientPayer::where('patient_id', $p->id)->where('payer_type', 'insurance')->firstOrFail()->ends_on->toDateString());

        $this->post('/patients', ['name' => 'Ihab Lotfy', 'gender' => 'M', 'phone' => '0111 222 3333', 'payer_type' => 'cash', 'insurer_id' => $mednet->id])->assertSessionHasNoErrors();
        $this->assertNull(Patient::where('name', 'Ihab Lotfy')->firstOrFail()->insurer_id);
    }
}
