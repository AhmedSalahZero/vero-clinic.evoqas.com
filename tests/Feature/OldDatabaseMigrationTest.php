<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\BooksCheck;
use App\Services\ChartOfAccounts;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A database that was installed with an old version and is updated: nothing may be lost, and the app must open with it.
 *
 *  - test 1 stops before every single update, puts a row in each table there is, runs that one update, and compares. A new migration and a
 *    new table are covered without a change here.
 *  - test 2 is one clinic that grew with the versions: it types what each version could keep, updates, and then opens the pages.
 */
class OldDatabaseMigrationTest extends TestCase
{
    /** What an update changes on purpose: [table.column => the new value, from the old row]. Everything else must stay as it was. */
    private function meant(string $update): array
    {
        return match (true) {
            str_contains($update, 'add_users_price_and_subscription_end') => [],
            str_contains($update, 'create_patients_tables')               => ['users.permissions' => fn ($u) => '["patients","clinical"]'],
            str_contains($update, 'create_patient_payers_table')          => ['users.permissions' => fn ($u) => '["patients","clinical","payer"]'],
            default => [],
        };
    }

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropAllTables();
        $this->beforeApplicationDestroyed(function () {
            Schema::dropAllTables();
            RefreshDatabaseState::$migrated = false;     // the next test builds its own database
        });
    }

    /** @return array<int, string> the files of the updates, in the order they run */
    private function updates(): array
    {
        return glob(database_path('migrations/*.php'));
    }

    private function runUpdates(array $paths): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $paths, '--realpath' => true, '--force' => true]), Artisan::output());
    }

    /** The updates before this one (all of them without it). */
    private function updateUpTo(?string $file = null): void
    {
        $this->runUpdates(array_values(array_filter($this->updates(), fn ($p) => $file === null || strcmp(basename($p), $file) < 0)));
    }

    // ── 1. one update at a time ─────────────────────────────────────────

    public function test_no_update_loses_or_changes_a_row_of_the_version_before_it(): void
    {
        foreach ($this->updates() as $path) {
            $before = $this->photo();
            $this->runUpdates([$path]);
            $this->assertNothingLost($before, basename($path));
            $this->fillEmptyTables();
        }

        // all of it was really there to be lost
        $empty = array_filter($this->tables(), fn ($t) => DB::table($t)->doesntExist());
        $this->assertSame([], array_values($empty), 'These tables had no row, so nothing about them was checked.');

        $before = $this->photo();
        $this->updateUpTo();
        $this->assertNothingLost($before, 'a second run');
        $this->assertSame(array_map('count', $before), array_map('count', $this->photo()), 'A second run of the updates adds nothing.');
    }

    /** @return array<int, string> */
    private function tables(): array
    {
        return array_values(array_diff(array_column(Schema::getTables(Schema::getCurrentSchemaName()), 'name'), ['migrations']));
    }

    /** Every row of every table: [table => [row, …]]. */
    private function photo(): array
    {
        $photo = [];
        foreach ($this->tables() as $table) {
            $photo[$table] = DB::table($table)->get()->map(fn ($r) => (array) $r)->all();
        }

        return $photo;
    }

    private function assertNothingLost(array $before, string $update): void
    {
        $meant = $this->meant($update);
        $lost  = [];
        foreach ($before as $table => $rows) {
            $this->assertTrue(Schema::hasTable($table), "{$update} removed the table {$table}.");
            $key = array_key_first($rows[0] ?? ['id' => 1]);
            $now = DB::table($table)->get()->keyBy($key);
            foreach ($rows as $row) {
                $new = $now->get($row[$key]);
                if (! $new) {
                    $lost[] = "{$table} {$row[$key]} is gone";

                    continue;
                }
                foreach ($row as $column => $value) {
                    if (! property_exists($new, $column)) {
                        $lost[] = "{$table}.{$column} was removed with its values";
                    } elseif ((string) $new->$column !== (string) (isset($meant["{$table}.{$column}"]) && $value !== null ? $meant["{$table}.{$column}"]($row) : $value)) {
                        $lost[] = "{$table}.{$column} was ".json_encode($value).' and is '.json_encode($new->$column);
                    }
                }
            }
        }
        $this->assertSame([], $lost, "{$update} lost or changed what was there.");
    }

    /** One row in every table that has none, its links pointing at rows that exist. */
    private function fillEmptyTables(): void
    {
        for ($round = 0; $round < 6; $round++) {
            foreach ($this->tables() as $table) {
                if (DB::table($table)->doesntExist()) {
                    $this->fill($table);
                }
            }
        }
    }

    private function fill(string $table): void
    {
        $links = [];
        foreach (Schema::getForeignKeys($table) as $k) {
            $links[$k['columns'][0]] = $k['foreign_table'];
        }

        $row = [];
        foreach (Schema::getColumns($table) as $c) {
            $name = $c['name'];
            if ($c['auto_increment']) {
                continue;
            }
            if (isset($links[$name])) {
                $id = DB::table($links[$name])->value('id');
                if ($id === null && ! $c['nullable']) {
                    return;                          // its parent has no row yet: the next round
                }
                $row[$name] = $id;
                continue;
            }
            $row[$name] = $this->special($table, $name) ?? ($c['default'] !== null && $c['default'] !== 'NULL' ? null : match (true) {
                in_array($c['type_name'], ['json', 'longtext'], true) => '[]',
                in_array($c['type_name'], ['date'], true) => '2026-10-05',
                in_array($c['type_name'], ['datetime', 'timestamp'], true) => '2026-10-05 09:00:00',
                in_array($c['type_name'], ['time'], true) => '09:00:00',
                in_array($c['type_name'], ['tinyint'], true) => 1,
                in_array($c['type_name'], ['int', 'smallint', 'bigint', 'mediumint'], true) => str_ends_with($name, '_ym') ? 202610 : 7,
                in_array($c['type_name'], ['decimal', 'float', 'double'], true) => 12.5,
                $c['type_name'] === 'enum' => trim(explode(',', substr($c['type'], 5, -1))[0], "'"),
                default => mb_substr(strrev((string) (100 + $this->n++)), 0, preg_match('/\((\d+)\)/', $c['type'], $m) ? (int) $m[1] : 3),
            });
            if ($row[$name] === null) {
                unset($row[$name]);                  // the default of the column
            }
        }
        DB::table($table)->insert($row);
    }

    /** Values the updates look at. */
    private function special(string $table, string $column): mixed
    {
        return ['users.role' => 'branch_manager', 'users.permissions' => '["patients"]', 'users.password' => 'x'][$table.'.'.$column] ?? null;
    }

    // ── 2. a clinic that grew with the versions ─────────────────────────

    private function insert(string $table, array $row): int
    {
        $row += array_intersect_key(['created_at' => now(), 'updated_at' => now()], array_flip(Schema::getColumnListing($table)));

        return (int) DB::table($table)->insertGetId($row);
    }

    public function test_an_old_clinic_is_updated_and_opens_with_all_its_data(): void
    {
        Carbon::setTestNow('2026-11-02 10:00:00');

        // ── the first version: an organization with its people and one entry in the books, without a number ──
        $this->updateUpTo('2026_11_03');
        $c = $this->insert('companies', ['name' => 'Old Clinic', 'currency' => 'EGP', 'plan_renews_at' => '2027-12-31 00:00:00', 'trial_ends_at' => '2026-05-01 00:00:00', 'features' => json_encode(array_fill_keys(array_keys(config('clinic.features')), true)), 'setup_completed_at' => now()]);
        $trial = $this->insert('companies', ['name' => 'On trial', 'currency' => 'EGP', 'trial_ends_at' => '2026-12-15 00:00:00']);
        $free  = $this->insert('companies', ['name' => 'No end', 'currency' => 'EGP']);
        $branch = $this->insert('branches', ['company_id' => $c, 'name' => 'Main', 'code' => 'MAIN']);
        $user = fn (string $role) => $this->insert('users', ['company_id' => $c, 'name' => ucfirst($role), 'email' => "{$role}@old.test", 'password' => bcrypt('x'), 'role' => $role, 'email_verified_at' => now()]);
        [$owner, $doctor, $nurse, $desk, $clerk] = [$user('owner'), $user('doctor'), $user('nurse'), $user('receptionist'), $user('accountant')];
        $account = [];
        foreach ([['1000', 'Cash', 'asset'], ['1010', 'Our bank', 'asset'], ['3000', 'Capital', 'equity']] as [$code, $name, $type]) {
            $account[$code] = $this->insert('accounts', ['company_id' => $c, 'code' => $code, 'name' => $name, 'type' => $type]);
        }
        $entry = $this->insert('journal_entries', ['company_id' => $c, 'branch_id' => $branch, 'date' => '2026-10-01', 'memo' => 'Capital']);
        foreach ([['1010', 50000, 0], ['3000', 0, 50000]] as [$code, $debit, $credit]) {
            $this->insert('journal_lines', ['company_id' => $c, 'journal_entry_id' => $entry, 'account_id' => $account[$code], 'debit' => $debit, 'credit' => $credit]);
        }

        // ── permissions were kept as a list before there was a clinical one and a payer one ──
        $this->updateUpTo('2026_11_04_000001');
        foreach ([$doctor, $nurse, $desk, $clerk] as $id) {
            DB::table('users')->where('id', $id)->update(['permissions' => '["patients"]']);
        }

        // ── patients, with the insurer typed by hand in three ways ──
        $this->updateUpTo('2026_11_04_000002');
        $patient = fn (int $n, array $over = []) => $this->insert('patients', $over + ['company_id' => $c, 'seq' => $n, 'code' => 'P-1000'.$n, 'name' => "Patient {$n}", 'gender' => 'F', 'phone' => "0100000000{$n}", 'created_at' => '2026-03-0'.$n.' 08:00:00']);
        $p = [1 => $patient(1), 2 => $patient(2, ['payer_type' => 'insurance', 'insurer_name' => 'MedNet', 'member_number' => 'M-2']), 3 => $patient(3, ['payer_type' => 'insurance', 'insurer_name' => ' mednet ']),
            4 => $patient(4, ['payer_type' => 'corporate', 'insurer_name' => 'شركة النيل']), 5 => $patient(5, ['payer_type' => 'insurance', 'insurer_name' => null])];

        // ── visits, with tests ordered before there was a laboratory screen ──
        $this->updateUpTo('2026_11_09');
        $this->insert('services', ['company_id' => $c, 'seq' => 1, 'code' => 'S01', 'category' => 'cons', 'name' => 'Consultation', 'price' => 300]);
        $lab = $this->insert('services', ['company_id' => $c, 'seq' => 2, 'code' => 'S02', 'category' => 'lab', 'name' => 'CBC', 'price' => 180]);
        $rad = $this->insert('services', ['company_id' => $c, 'seq' => 3, 'code' => 'S03', 'category' => 'rad', 'name' => 'X-ray', 'price' => 350]);
        $visit = $this->insert('visits', ['company_id' => $c, 'branch_id' => $branch, 'patient_id' => $p[1], 'doctor_id' => $doctor, 'visit_date' => '2026-10-20', 'status' => 'open']);
        $again = $this->insert('visits', ['company_id' => $c, 'branch_id' => $branch, 'patient_id' => $p[2], 'doctor_id' => $doctor, 'visit_date' => '2026-10-21', 'status' => 'open']);
        $third = $this->insert('visits', ['company_id' => $c, 'branch_id' => $branch, 'patient_id' => $p[3], 'doctor_id' => $doctor, 'visit_date' => '2026-10-22', 'status' => 'open']);
        $order = fn (string $kind, int $service, string $name, string $at, int $on) => $this->insert('visit_orders', ['company_id' => $c, 'visit_id' => $on, 'service_id' => $service, 'kind' => $kind, 'name' => $name, 'created_at' => $at]);
        $order('lab', $lab, 'CBC', '2026-09-30 10:00:00', $visit);
        $order('lab', $lab, 'CBC', '2026-10-01 10:00:00', $again);
        $order('lab', $lab, 'CBC', '2026-10-02 10:00:00', $third);
        $order('rad', $rad, 'X-ray', '2026-10-02 10:00:00', $visit);

        // ── a credit note from before insurers had a share of it ──
        $this->updateUpTo('2026_11_12');
        $insurer = DB::table('insurers')->where('name', 'MedNet')->value('id');
        $line = fn (array $l, int $e) => $this->insert('journal_lines', ['company_id' => $c, 'journal_entry_id' => $e, 'account_id' => DB::table('accounts')->where('company_id', $c)->where('code', $l[0])->value('id'), 'debit' => $l[1], 'credit' => $l[2]]);
        $post = function (int $seq, array $lines) use ($c, $branch, $line) {
            $e = $this->insert('journal_entries', ['company_id' => $c, 'branch_id' => $branch, 'date' => '2026-11-01', 'number' => sprintf('JV-2026-11-%05d', $seq), 'number_ym' => 202611, 'number_seq' => $seq]);
            foreach ($lines as $l) {
                $line($l, $e);
            }

            return $e;
        };
        $invoice = $this->insert('invoices', ['company_id' => $c, 'branch_id' => $branch, 'number' => 'INV-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'patient_id' => $p[1], 'status' => 'issued', 'invoice_date' => '2026-11-01', 'currency' => 'EGP',
            'subtotal' => 600, 'total' => 600, 'patient_share' => 600, 'credited_amount' => 300, 'issued_at' => now(), 'journal_entry_id' => $post(1, [['1100', 600, 0], ['4010', 0, 600]])]);
        $note = $this->insert('credit_notes', ['company_id' => $c, 'branch_id' => $branch, 'number' => 'CN-2026-11-00001', 'series_ym' => 202611, 'seq' => 1, 'invoice_id' => $invoice, 'patient_id' => $p[1], 'credit_date' => '2026-11-01',
            'subtotal' => 300, 'total' => 300, 'reason' => 'Not given', 'settlement' => 'none', 'journal_entry_id' => $post(2, [['4010', 300, 0], ['1100', 0, 300]])]);

        // ── an asset bought before there were loans ──
        $this->updateUpTo('2026_12_31');
        $asset = fn (int $seq, string $source, ?int $entry = null) => $this->insert('fixed_assets', ['company_id' => $c, 'branch_id' => $branch, 'seq' => $seq, 'code' => "FA-000{$seq}", 'name' => 'Ultrasound', 'category' => 'medical', 'purchase_date' => '2026-11-01', 'cost' => 12000,
            'life_months' => 24, 'start_month' => '2026-12', 'source' => $source, 'paid_from' => 'bank', 'purchase_entry_id' => $entry]);
        $bought  = $asset(1, 'purchase', $post(3, [['1300', 12000, 0], ['1010', 0, 12000]]));
        $brought = $asset(2, 'opening');
        $before  = $this->photo();

        // ── today ──
        $this->updateUpTo();
        $this->assertNothingLost(array_diff_key($before, ['fixed_assets' => 1]), 'the last updates');

        // the subscription ends on the day it did
        $this->assertSame(['2027-12-31', '2026-12-15', null], [$this->of('companies', $c)->subscription_ends_at, $this->of('companies', $trial)->subscription_ends_at, $this->of('companies', $free)->subscription_ends_at]);

        // people keep what they could do; who had no list still follows his role
        $permissions = fn (int $id) => json_decode((string) $this->of('users', $id)->permissions, true);
        $this->assertSame([null, ['patients', 'clinical'], ['patients', 'clinical'], ['patients', 'payer'], ['patients']], array_map($permissions, [$owner, $doctor, $nurse, $desk, $clerk]));
        $this->assertSame([$doctor], DB::table('doctor_profiles')->pluck('user_id')->all());

        // every patient has a payer from the day he was registered, and one insurer was made out of the names typed for it
        $this->assertSame([1, 1, 1, 1, 1], array_map(fn ($id) => DB::table('patient_payers')->where('patient_id', $id)->count(), array_values($p)));
        $this->assertSame('2026-03-02', DB::table('patient_payers')->where('patient_id', $p[2])->value('starts_on'));
        $this->assertSame(['MedNet', 'شركة النيل'], DB::table('insurers')->where('company_id', $c)->orderBy('id')->pluck('name')->all());
        foreach (['patients' => 'id', 'patient_payers' => 'patient_id'] as $table => $key) {
            $of = fn (int $n) => DB::table($table)->where($key, $p[$n])->value('insurer_id');
            $this->assertSame([null, $insurer, $insurer, null], [$of(1), $of(2), $of(3), $of(5)], $table);
            $this->assertNotNull($of(4));
        }

        // the orders are requests now, numbered in the month they were made
        $this->assertSame(['LAB-2026-09-00001', 'LAB-2026-10-00001', 'LAB-2026-10-00002', 'RAD-2026-10-00001'], DB::table('investigations')->orderBy('id')->pluck('number')->all());

        // the credit note was the patient's alone, and the asset was paid for in full; the one brought in at the opening was not bought here
        $this->assertSame([300.0, 0.0], [(float) $this->of('credit_notes', $note)->patient_total, (float) $this->of('credit_notes', $note)->insurer_total]);
        $this->assertSame([12000.0, 0.0], [(float) $this->of('fixed_assets', $bought)->down_payment, (float) $this->of('fixed_assets', $brought)->down_payment]);

        // the chart of accounts is complete, and a name the clinic changed is still its own
        $fresh = Company::factory()->create();
        app(ChartOfAccounts::class)->seed($fresh);
        foreach ([$c, $trial, $free] as $id) {
            $this->assertSame([], array_values(array_diff(DB::table('accounts')->where('company_id', $fresh->id)->pluck('code')->all(), DB::table('accounts')->where('company_id', $id)->pluck('code')->all())), 'Accounts missing from an old organization.');
        }
        $this->assertSame('Our bank', DB::table('accounts')->where('company_id', $c)->where('code', '1010')->value('name'));

        // the books agree, and the pages open
        $this->assertSame([], array_values(array_filter(BooksCheck::run($c)['checks'], fn ($x) => ! $x['ok'])));
        DB::table('users')->where('id', $owner)->update(['is_active' => true]);
        $this->actingAs(User::withoutGlobalScopes()->findOrFail($owner));
        foreach (['/dashboard', '/patients', "/patients/{$p[1]}", "/patients/{$p[3]}", '/insurers', "/insurers/{$insurer}", "/visits/{$visit}", '/lab', '/radiology', '/invoices', "/invoices/{$invoice}", '/claims', '/assets', "/assets/{$bought}", "/assets/{$brought}",
            '/auditor/journal', '/auditor/checks', '/auditor/trial', '/reports', '/statements', '/tax', '/payroll', '/doctors', '/appointments', '/users'] as $url) {
            $r = $this->get($url);
            $this->assertSame(200, $r->getStatusCode(), "{$url} with old data: ".($r->exception?->getMessage() ?? $r->headers->get('Location')));
        }
        Carbon::setTestNow();
    }

    // ── 3. the updates of 14 January 2027 ───────────────────────────────

    /** Who has Expenses in a list of his own gets the new "Cash and bank" screen. Nobody else changes, and going back takes only that. */
    public function test_the_cash_and_bank_screen_and_the_three_new_columns_change_nothing_else(): void
    {
        $this->updateUpTo('2027_01_14');
        $c = $this->insert('companies', ['name' => 'Old Clinic', 'currency' => 'EGP']);
        $user = fn (string $role, ?array $list) => $this->insert('users', ['company_id' => $c, 'name' => $role, 'email' => uniqid($role).'@old.test', 'password' => 'x', 'role' => $role, 'permissions' => $list === null ? null : json_encode($list)]);
        $lists = [
            [$user('accountant', ['is', 'expenses']), ['is', 'expenses', 'money']], [$user('branch_manager', ['expenses', 'patients']), ['expenses', 'patients', 'money']],
            [$user('accountant', ['is']), ['is']], [$user('branch_manager', []), []], [$user('cashier', ['cashier', 'expenses']), ['cashier', 'expenses']],
            [$user('accountant', null), null], [$user('owner', null), null],
        ];
        $doctor   = $user('doctor', null);
        $patient  = $this->insert('patients', ['company_id' => $c, 'seq' => 1, 'code' => 'P-10001', 'name' => 'Mona', 'gender' => 'F', 'phone' => '01000000001']);
        $terms    = $this->insert('doctor_contracts', ['company_id' => $c, 'user_id' => $doctor, 'starts_on' => '2026-10-01', 'categories' => '[]', 'fixed_monthly' => 5000]);
        $employee = $this->insert('employees', ['company_id' => $c, 'seq' => 1, 'code' => 'EMP-0001', 'name' => 'Reda', 'job_title' => 'Clerk', 'department' => 'admin', 'join_date' => '2026-01-01', 'end_date' => '2026-11-10', 'status' => 'left']);
        $old      = $this->photo();
        $new      = array_values(array_filter($this->updates(), fn ($p) => str_starts_with(basename($p), '2027_01_14_00000') && basename($p) < '2027_01_14_000005'));
        $this->assertCount(4, $new);

        $this->runUpdates($new);

        $seen = fn () => array_map(fn ($l) => json_decode((string) $this->of('users', $l[0])->permissions, true), $lists);
        $this->assertSame(array_column($lists, 1), $seen());
        $this->assertNothingLost(array_diff_key($old, ['users' => 1]), 'the updates of 14 January');
        $this->assertEquals([0, 0, null], [$this->of('patients', $patient)->no_known_allergies, $this->of('doctor_contracts', $terms)->in_payroll, $this->of('employees', $employee)->away]);

        foreach (array_reverse($new) as $file) {
            (require $file)->down();
        }
        $this->assertEquals($old, array_diff_key($this->photo(), ['migrations' => 1]), 'Going back leaves everything as it was.');
    }

    private function of(string $table, int $id): object
    {
        return DB::table($table)->where('id', $id)->first();
    }
}
