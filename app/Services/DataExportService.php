<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Export my data": a copy of the clinic's own records as CSV files in one zip (opens in Excel), for the owner — a backup you can read, or a way to move on.
 *
 *  · Only THIS clinic's rows: every table is read with the clinic's id, and a table that does not carry it is never exported.
 *  · Groups: people · billing · accounting · purchasing · staff (salaries) · assets · lab (requests, no results) · medical (clinical details, notes, results — needs a tick).
 *    Without the medical group, the clinical columns of patients (allergies, conditions …) and visits (complaint, examination, plan …) are left out of their files.
 *  · The tables are copied as they are, with their ids, so one file can be tied to another (patient_id is the id in patients.csv). Dates are year-month-day.
 *  · Never exported: passwords and sign-in tokens, files and images (only their names), anything of another clinic.
 *  · A cell that starts with = + - or @ is prefixed with an apostrophe, so a spreadsheet can never run it as a formula.
 */
class DataExportService
{
    /** group → tables (a table that does not exist yet is skipped) */
    public const GROUPS = [
        'people'     => ['patients', 'patient_payers', 'appointments', 'queue_entries', 'waiting_entries', 'visits', 'visit_services'],
        'billing'    => ['services', 'invoices', 'invoice_lines', 'payments', 'credit_notes', 'credit_note_lines', 'packages', 'patient_packages', 'package_sessions', 'insurers', 'insurer_contracts', 'contract_services', 'claims', 'claim_invoices', 'claim_payments', 'claim_writeoffs'],
        'accounting' => ['accounts', 'journal_entries', 'journal_lines', 'accounting_periods', 'opening_balances', 'year_closings', 'tax_filings', 'tax_payments', 'adjustment_entries', 'adjustment_lines', 'money_movements'],
        'purchasing' => ['suppliers', 'supplier_bills', 'supplier_bill_lines', 'supplier_bill_installments', 'supplier_payments', 'expenses', 'expense_categories'],
        'staff'      => ['users', 'employees', 'employee_pay_items', 'attendance_marks', 'leave_requests', 'payroll_runs', 'payroll_lines', 'payroll_payments', 'doctor_contracts', 'doctor_contract_fees', 'commission_statements', 'commission_lines', 'doctor_payments', 'doctor_leaves'],
        'assets'     => ['fixed_assets', 'depreciation_runs', 'depreciation_lines', 'loans', 'loan_installments'],
        'lab'        => ['investigations'],
        'medical'    => ['visit_vitals', 'diagnoses', 'visit_diagnoses', 'visit_prescriptions', 'visit_orders', 'investigation_results', 'patient_documents', 'investigation_files'],
    ];

    /** The groups that hold sensitive records and are asked for on purpose. */
    public const SENSITIVE = ['medical'];

    /** Columns never written, in any table. */
    private const NEVER = ['password', 'remember_token', 'path', 'permissions'];

    /** The clinical columns kept out of the ordinary files and written only with the medical group. */
    private const CLINICAL = [
        'patients' => ['blood_group', 'allergies', 'no_known_allergies', 'chronic_conditions', 'surgeries', 'family_history', 'emergency_contact', 'emergency_details'],
        'visits'   => ['chief_complaint', 'examination', 'plan', 'follow_up_days', 'sick_leave_days'],
    ];

    /** @return array<string, array<int, string>> group → the tables that exist and carry the clinic's id */
    public static function available(): array
    {
        $out = [];
        foreach (self::GROUPS as $group => $tables) {
            $out[$group] = array_values(array_filter($tables, fn ($t) => Schema::hasTable($t) && Schema::hasColumn($t, 'company_id')));
        }

        return $out;
    }

    /** @return array<string, array{tables: int, rows: int}> */
    public static function overview(int $companyId): array
    {
        $out = [];
        foreach (self::available() as $group => $tables) {
            $out[$group] = ['tables' => count($tables), 'rows' => array_sum(array_map(fn ($t) => DB::table($t)->where('company_id', $companyId)->count(), $tables))];
        }

        return $out;
    }

    /**
     * Write the zip and return its path (the caller sends it and deletes it).
     *
     * @param  array<int, string>  $groups
     * @return array{path: string, files: array<string, int>}
     */
    public static function build(User $by, array $groups): array
    {
        $available = self::available();
        $groups    = array_values(array_intersect(array_keys(self::GROUPS), $groups));
        $withMedical = in_array('medical', $groups, true);
        $company = $by->company;

        $zipPath = tempnam(sys_get_temp_dir(), 'vero-export');
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $temps   = [];
        $files   = [];

        foreach ($groups as $group) {
            foreach ($available[$group] as $table) {
                $skip = $withMedical ? [] : (self::CLINICAL[$table] ?? []);
                [$tmp, $rows] = self::csv($table, $company->id, $skip);
                $temps[] = $tmp;
                $zip->addFile($tmp, "{$group}/{$table}.csv");
                $files["{$group}/{$table}.csv"] = $rows;
            }
        }

        $zip->addFromString('README.txt', self::readme($by, $groups, $files));
        $zip->close();
        foreach ($temps as $t) {
            @unlink($t);
        }

        return ['path' => $zipPath, 'files' => $files];
    }

    /**
     * One table as a CSV file in a temporary place.
     *
     * @param  array<int, string>  $skip  columns left out
     * @return array{0: string, 1: int} the file and the number of rows
     */
    private static function csv(string $table, int $companyId, array $skip): array
    {
        $path = tempnam(sys_get_temp_dir(), 'vero-csv');
        $h    = fopen($path, 'w');
        fwrite($h, "\xEF\xBB\xBF");                                                 // so Excel reads it as UTF-8
        $rows = 0;
        $head = null;

        DB::table($table)->where('company_id', $companyId)->orderBy('id')->chunkById(1000, function ($chunk) use ($h, &$rows, &$head, $skip) {
            foreach ($chunk as $r) {
                $row = (array) $r;
                $row = array_filter($row, fn ($k) => ! self::hidden($k, $skip), ARRAY_FILTER_USE_KEY);

                if ($head === null) {
                    $head = array_keys($row);
                    fputcsv($h, $head, ',', '"', '');
                }
                fputcsv($h, array_map(fn ($v) => self::safe($v), array_values($row)), ',', '"', '');
                $rows++;
            }
        });

        if ($head === null) {                                                       // an empty table still gets its headings
            $cols = array_values(array_filter(Schema::getColumnListing($table), fn ($c) => ! self::hidden($c, $skip)));
            fputcsv($h, $cols, ',', '"', '');
        }
        fclose($h);

        return [$path, $rows];
    }

    private static function hidden(string $column, array $skip): bool
    {
        return in_array($column, $skip, true) || in_array($column, self::NEVER, true) || str_ends_with($column, '_path') || str_ends_with($column, '_token');
    }

    /** A value for a spreadsheet: never a formula. */
    private static function safe($v)
    {
        if (is_string($v) && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($v)) {
            return "'".$v;
        }

        return $v;
    }

    private static function readme(User $by, array $groups, array $files): string
    {
        $lines = [
            'Vero Clinics — data export', str_repeat('=', 26), '',
            'Clinic:      '.$by->company->name, 'Exported by: '.$by->name.' ('.$by->email.')', 'Date:        '.now()->format('Y-m-d H:i'), 'Groups:      '.implode(', ', $groups), '',
            'WHAT THIS IS', 'A copy of the clinic\'s own records, one CSV file per table, grouped in folders. Open them in Excel (UTF-8).',
            'The tables are copied as they are, with their ids, so one file can be tied to another: patient_id in invoices.csv is the id in patients.csv.',
            'Dates are year-month-day; amounts are plain numbers; yes/no columns are 1 and 0.',
            'Passwords, sign-in details and attached files are never included (a document list holds only the file names).', '',
            'FILES  (rows)', str_repeat('-', 14),
        ];
        foreach ($files as $name => $n) {
            $lines[] = str_pad($name, 48).$n;
        }
        $lines[] = '';
        $lines[] = in_array('medical', $groups, true) ? 'This export INCLUDES medical records. Keep it as private as the records themselves.' : 'The medical records (clinical details, notes, results) are not in this export.';

        return implode("\r\n", $lines)."\r\n";
    }
}
