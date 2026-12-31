<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Deleting an organization removes it and everything that belongs to it — and nothing else. */
class OrganizationDeleteTest extends TestCase
{
    use RefreshDatabase;

    /** An organization with people, history and accounting data in every place we keep some. */
    private function fullOrganization(string $name): array
    {
        $company = $this->makeCompany(['name' => $name]);
        $owner   = $this->makeUser(UserRole::Owner, $company);
        $doctor  = $this->makeUser(UserRole::Doctor, $company);
        $gone    = $this->makeUser(UserRole::Nurse, $company, ['is_active' => false]);
        $branch  = Branch::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $account = DB::table('accounts')->where('company_id', $company->id)->first();

        $entry = DB::table('journal_entries')->insertGetId([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'date' => now()->toDateString(), 'memo' => 'Test',
            'created_by' => $owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('journal_lines')->insert([
            'company_id' => $company->id, 'journal_entry_id' => $entry, 'account_id' => $account->id,
            'debit' => 10, 'credit' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('user_login_activities')->insert(['user_id' => $doctor->id, 'login_at' => now(), 'activity_date' => now()->toDateString(), 'type' => 'login']);
        DB::table('sessions')->insert(['id' => 'sess-'.$company->id, 'user_id' => $doctor->id, 'payload' => 'x', 'last_activity' => time()]);
        DB::table('password_reset_tokens')->insert(['email' => $doctor->email, 'token' => 'x', 'created_at' => now()]);
        DB::table('audit_logs')->insert(['company_id' => $company->id, 'user_id' => $owner->id, 'event' => 'user.updated', 'description' => 'x', 'created_at' => now()]);
        DB::table('subscription_renewals')->insert(['company_id' => $company->id, 'kind' => 'created', 'created_at' => now()]);

        return [$company, $owner, $doctor, $gone];
    }

    public function test_the_super_admin_deletes_an_organization_with_all_its_data(): void
    {
        [$company, $owner, $doctor, $gone] = $this->fullOrganization('Doomed Clinic');
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed Clinic'])
            ->assertRedirect('/platform/organizations')->assertSessionHas('success');

        $this->assertNull(Company::find($company->id));
        foreach ([$owner, $doctor, $gone] as $person) {
            $this->assertNull(User::find($person->id), 'every person goes, active or not — none is left as an orphan');
        }
        $this->assertSame(0, Branch::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('accounts')->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('journal_entries')->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('journal_lines')->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('user_login_activities')->where('user_id', $doctor->id)->count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $doctor->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', $doctor->email)->count());
        $this->assertSame(0, DB::table('audit_logs')->where('company_id', $company->id)->count());
        $this->assertSame(0, DB::table('subscription_renewals')->where('company_id', $company->id)->count());
        $this->assertNotNull(User::find($super->id), 'the Super Admin is never touched');
    }

    public function test_no_table_keeps_anything_with_the_deleted_organizations_id(): void
    {
        // Looks at every table that has a company_id — including ones added by later phases —
        // so a new module that forgets to be cleaned up on delete is caught here.
        [$company] = $this->fullOrganization('Doomed Clinic');
        $id = $company->id;

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$id}", ['confirm_name' => 'Doomed Clinic']);

        foreach (Schema::getTableListing() as $table) {
            $table = preg_replace('/^.*\./', '', $table);
            if ($table !== 'companies' && Schema::hasColumn($table, 'company_id')) {
                $this->assertSame(0, DB::table($table)->where('company_id', $id)->count(), "{$table} still has data of the deleted organization");
            }
        }
        $this->assertFalse(DB::table('companies')->where('id', $id)->exists());
    }

    public function test_other_organizations_are_not_touched(): void
    {
        [$doomed] = $this->fullOrganization('Doomed Clinic');
        [$safe, $safeOwner, $safeDoctor] = $this->fullOrganization('Safe Clinic');

        $accounts = DB::table('accounts')->where('company_id', $safe->id)->count();

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->delete("/platform/organizations/{$doomed->id}", ['confirm_name' => 'Doomed Clinic']);

        $this->assertNotNull(Company::find($safe->id));
        $this->assertNotNull(User::find($safeOwner->id));
        $this->assertNotNull(User::find($safeDoctor->id));
        $this->assertSame($accounts, DB::table('accounts')->where('company_id', $safe->id)->count());
        $this->assertSame(1, DB::table('journal_entries')->where('company_id', $safe->id)->count());
        $this->assertSame(1, DB::table('subscription_renewals')->where('company_id', $safe->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $safeDoctor->id)->count());
    }

    public function test_the_name_must_be_typed_exactly(): void
    {
        [$company] = $this->fullOrganization('Doomed Clinic');
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'doomed'])->assertSessionHasErrors('confirm_name');
        $this->delete("/platform/organizations/{$company->id}", [])->assertSessionHasErrors('confirm_name');

        $this->assertNotNull(Company::find($company->id));
        $this->assertSame(3, User::where('company_id', $company->id)->count());
    }

    public function test_only_the_super_admin_from_outside_can_delete(): void
    {
        [$company, $owner] = $this->fullOrganization('Doomed Clinic');

        $this->actingAs($owner)->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed Clinic'])->assertForbidden();

        // Not even a Super Admin who has "entered" it: inside, they are acting as its admin.
        $super = $this->makeUser(UserRole::SuperAdmin);
        $this->actingAs($super)->post("/platform/organizations/{$company->id}/enter");
        $this->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed Clinic'])->assertForbidden();

        $this->assertNotNull(Company::find($company->id));
    }

    public function test_a_platform_note_remains_that_it_was_deleted_and_by_whom(): void
    {
        [$company] = $this->fullOrganization('Doomed Clinic');
        $super = $this->makeUser(UserRole::SuperAdmin);

        $this->actingAs($super)->delete("/platform/organizations/{$company->id}", ['confirm_name' => 'Doomed Clinic']);

        $line = AuditLog::where('event', 'org.deleted')->firstOrFail();
        $this->assertNull($line->company_id, 'a platform-level line, not inside the deleted organization');
        $this->assertSame($super->id, $line->user_id);
        $this->assertSame('Doomed Clinic', $line->properties['name']);
        $this->assertSame(3, $line->properties['users']);
    }

    public function test_the_list_tells_what_a_delete_would_remove(): void
    {
        $this->fullOrganization('Doomed Clinic');

        $this->actingAs($this->makeUser(UserRole::SuperAdmin))->get('/platform/organizations')
            ->assertInertia(fn ($p) => $p->where('companies.data.0.delete_info.users', 3)->where('companies.data.0.delete_info.entries', 1)->where('companies.data.0.delete_info.branches', 1));
    }

    public function test_uploaded_import_files_go_with_the_organization(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $disk     = \Illuminate\Support\Facades\Storage::disk('local');
        [$doomed] = $this->fullOrganization('Doomed Clinic');
        [$safe]   = $this->fullOrganization('Safe Clinic');
        $disk->put("imports/{$doomed->id}/patients.csv", 'names and phones');
        $disk->put("companies/{$doomed->id}/doc.pdf", 'x');
        $disk->put("imports/{$safe->id}/patients.csv", 'names and phones');
        $this->actingAs($this->makeUser(UserRole::SuperAdmin));

        $this->delete("/platform/organizations/{$doomed->id}", ['confirm_name' => 'Doomed Clinic'])->assertSessionHas('success');
        $disk->assertMissing("imports/{$doomed->id}/patients.csv");
        $disk->assertMissing("companies/{$doomed->id}/doc.pdf");
        $disk->assertExists("imports/{$safe->id}/patients.csv");

        // An organization that never uploaded anything.
        [$plain] = $this->fullOrganization('Plain Clinic');
        $this->delete("/platform/organizations/{$plain->id}", ['confirm_name' => 'Plain Clinic'])->assertSessionHas('success');
    }
}
