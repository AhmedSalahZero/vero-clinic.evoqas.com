<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The foundation tables exist with the agreed columns. Run:  php artisan test --filter=DatabaseStructureTest */
class DatabaseStructureTest extends TestCase
{
    use RefreshDatabase;

    /** table => columns that must exist (more may be added by later phases). */
    private function expected(): array
    {
        return [
            'companies'                => ['id', 'name', 'name_ar', 'features', 'clinic_type', 'is_active', 'commercial_register', 'tax_number', 'phone', 'email', 'country', 'settings', 'setup_completed_at', 'max_users', 'price_per_user', 'subscription_ends_at'],
            'branches'                 => ['id', 'company_id', 'name', 'code'],
            'users'                    => ['id', 'company_id', 'branch_id', 'name', 'email', 'password', 'role', 'language', 'theme', 'invited_at', 'permissions'],
            'accounts'                 => ['id', 'company_id', 'code', 'name', 'type'],
            'journal_entries'          => ['id', 'company_id', 'branch_id', 'is_opening_balance'],
            'journal_lines'            => ['id', 'journal_entry_id', 'account_id'],
            'sessions'                 => ['id', 'user_id'],
            'password_reset_tokens'    => ['email', 'token'],
            'user_login_activities'    => ['id'],
            'email_verification_codes' => ['id'],
            'deletion_logs'            => ['id'],
            'subscription_renewals'    => ['id', 'company_id', 'kind', 'previous_ends_at', 'ends_at', 'max_users', 'price_per_user', 'recorded_by', 'created_at'],
            'audit_logs'               => ['id', 'company_id', 'user_id', 'event', 'description', 'subject_type', 'subject_id', 'properties', 'ip', 'created_at'],
        ];
    }

    public function test_every_table_and_column_exists(): void
    {
        foreach ($this->expected() as $table => $columns) {
            $this->assertTrue(Schema::hasTable($table), "Table {$table} is missing");
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} is missing");
            }
        }
    }

    public function test_the_activity_record_is_write_once(): void
    {
        $this->assertFalse(Schema::hasColumn('audit_logs', 'updated_at'), 'audit lines are never edited, so there is no updated_at');
    }

    public function test_the_old_bookkeeping_only_tables_are_gone(): void
    {
        foreach (['documents', 'custodies', 'inventory_items'] as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} should not exist in the foundation");
        }
    }
}
