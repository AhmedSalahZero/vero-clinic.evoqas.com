<?php

namespace Tests\Feature;

use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesClinics;
use Tests\Feature\Golden\ComparesTheMonth;
use Tests\Feature\Golden\PlaysTheMonth;
use Tests\TestCase;

/**
 * The golden month: December 2035 of a clinic with two branches, played through the real addresses, then compared with
 * tests/Fixtures/golden/month.json. That file is worked out by make.py from the rules in docs/ and never from the app.
 *
 * The month is played once for the whole file and everything the screens showed is kept, so each test only compares.
 * A red test that is not about the story means a screen shows another number than the rules give.
 */
class GoldenMonthTest extends TestCase
{
    use ComparesTheMonth, CreatesClinics, PlaysTheMonth, RefreshDatabase;

    private const DAYS = ['last_day', 'month_done', 'year_closed'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheMonth();
    }

    // ── the books ───────────────────────────────────────────────────────

    public function test_every_event_puts_in_the_books_what_the_rules_say(): void
    {
        $this->assertGreaterThan(200, count(self::$story['events']));
        $this->assertSame([], self::$gaps, 'each line is one event');
    }

    public function test_trial_balance_and_general_ledger(): void
    {
        foreach ([...self::DAYS, 'new_year'] as $day) {
            $want = self::$story['shots'][$day];
            $trial = $this->seen($day, 'trial')['trial'];
            $this->sameList("{$day} trial", $want['trial'], $this->rows($trial['rows'], 'code', ['debit', 'credit']));
            $this->same("{$day} trial, both sides", $trial['debit'], $trial['credit']);
            if (isset($want['ledger'])) {
                $this->sameList("{$day} ledger", $want['ledger'], $this->rows($this->seen($day, 'ledger')['rows'], 'code', ['opening', 'debit', 'credit', 'closing']));
            }
        }
        foreach (['1000', '1010', '1100', '1110', '2000', '2100', '2300', '4040', '5100'] as $code) {
            $page = $this->seen('month_done', "ledger {$code}");
            [$opening, $debit, $credit, $closing] = self::$story['shots']['month_done']['ledger'][$code];
            $sign = $code[0] === '1' || $code[0] === '5' ? 1 : -1;
            $this->same("account {$code} opening", $opening, abs($page['opening']) * ($opening < 0 ? -1 : 1));
            $this->same("account {$code} debits", $debit, array_sum(array_column($page['rows'], 'debit')));
            $this->same("account {$code} credits", $credit, array_sum(array_column($page['rows'], 'credit')));
            $this->same("account {$code} closing", $closing * $sign, $page['closing'] * ($page['closing'] * $closing * $sign < 0 ? -1 : 1));
        }
        $this->done();
    }

    /** The journal lists every entry, each balanced, and says which paper it came from. */
    public function test_the_journal_lists_every_entry(): void
    {
        $entries = collect($this->csvFiles(self::$files['export'])['journal_entries.csv'])->filter(fn ($e) => str_starts_with($e['date'], '2035-12'));
        $this->same('entries of December', $entries->count(), $this->seen('year_closed', 'journal')['entries']['total']);
        $rows = collect($this->sheet('journal')[0])->filter(fn ($r) => str_starts_with((string) ($r[0] ?? ''), 'JV-'));
        $this->same('entries in the file', $entries->count(), $rows->count());
        $debits = array_sum(array_column(self::$story['shots']['year_closed']['ledger'], 1));
        $this->same('all the debits', $debits, $rows->sum(fn ($r) => $r[4]));
        $this->done();
    }

    /** docs/AUDITOR_AREA.md: the journal says where each entry came from. "Other" says nothing. */
    public function test_the_journal_says_where_every_entry_came_from(): void
    {
        $unknown = collect($this->sheet('journal')[0])->filter(fn ($r) => ($r[3] ?? null) === __('ui.au_kind_other'));
        $this->assertSame([], $unknown->map(fn ($r) => preg_replace(['/^Reversal of \S+ — /', '/ [A-Z]{2,}-?\d.*$/'], '', $r[2]))->unique()->values()->all());
    }

    // ── the statements ──────────────────────────────────────────────────

    public function test_profit_and_loss_of_the_month_the_year_and_each_branch(): void
    {
        foreach (self::DAYS as $day) {
            foreach (['month', 'year', 'month_maadi', 'month_heliopolis'] as $period) {
                $this->compareIncome("{$day} {$period}", self::$story['shots'][$day]['income'][$period], $this->seen($day, "statements {$period}")['pack']['income']['current']);
            }
        }
        $this->compareIncome('1 January', self::$story['shots']['new_year']['income'], $this->seen('new_year', 'statements month')['pack']['income']['current']);
        $this->done();
    }

    public function test_what_we_own_and_owe(): void
    {
        foreach ([...self::DAYS, 'new_year'] as $day) {
            $want = self::$story['shots'][$day]['balance'];
            $page = $this->seen($day, 'statements year')['pack']['balance']['current'];
            $lines = [];
            foreach (['current_assets', 'fixed_assets', 'current_liabilities', 'long_term_liabilities', 'equity'] as $part) {
                $lines += array_column($page[$part]['lines'], 'amount', 'code');
            }
            $this->sameList("{$day} balance", $want['lines'], $lines);
            $this->same("{$day} own", $want['assets'], $page['assets']);
            $this->same("{$day} owe", $want['liabilities'], $page['liabilities']);
            $this->same("{$day} equity", $want['equity'], $page['equity_total']);
            $this->same("{$day} profit of the year", $want['profit'], $page['current_profit']);
        }
        $this->done();
    }

    public function test_cash_flow(): void
    {
        foreach (self::DAYS as $day) {
            foreach (['month', 'year'] as $period) {
                $want = self::$story['shots'][$day]['cash_flow'][$period];
                $page = $this->seen($day, "statements {$period}")['pack']['cash'];
                foreach (['operating', 'investing', 'financing'] as $part) {
                    $this->same("{$day} {$period} {$part}", $want[$part], $page[$part]['total']);
                }
                $keys = array_column($page['investing']['lines'], 'amount', 'key');
                $this->same("{$day} {$period} equipment sold", $want['sold'], $keys['equipment_sold'] ?? 0);
                $this->same("{$day} {$period} equipment bought", $want['bought'], $keys['equipment_bought'] ?? 0);
                foreach (['opening_cash', 'net_change', 'closing_cash'] as $total) {
                    $this->same("{$day} {$period} {$total}", $want[$total], $page[$total]);
                }
            }
        }
        $this->done();
    }

    // ── the papers ──────────────────────────────────────────────────────

    public function test_every_invoice_on_its_page_and_in_the_list(): void
    {
        $list = collect($this->seen('year_closed', 'invoices')['invoices']['data'])->keyBy('id');
        foreach (self::$story['shots']['year_closed']['invoices'] as $key => $want) {
            $page = $this->seen('year_closed', "invoice {$key}");
            $i = $page['invoice'];
            $row = $list[$i['id']];
            foreach (['status' => 'status', 'total' => 'total', 'subtotal' => 'subtotal', 'discount' => 'discount_amount', 'vat' => 'vat_amount', 'patient' => 'patient_share', 'insurer' => 'insurer_share'] as $ours => $theirs) {
                $this->same("{$key} page {$ours}", $want[$ours], $i[$theirs]);
            }
            foreach (['total' => 'total', 'patient' => 'patient_share', 'insurer' => 'insurer_share', 'paid' => 'paid', 'due' => 'due', 'insurer_due' => 'insurer_due'] as $ours => $theirs) {
                $this->same("{$key} list {$ours}", $want[$ours], $row[$theirs]);
            }
            if ($want['status'] === 'issued') {
                foreach (['paid', 'credited', 'due'] as $field) {
                    $this->same("{$key} page {$field}", $want[$field], $page['billing'][$field] ?? null);
                }
            }
        }
        $tiles = $this->seen('year_closed', 'invoices')['tiles'];
        $this->same('tile patients', self::$story['shots']['year_closed']['receivables']['patients'], $tiles['patients']);
        $this->same('tile insurers', self::$story['shots']['year_closed']['receivables']['insurers'], $tiles['insurers']);
        $this->done();
    }

    public function test_every_receipt_and_credit_note(): void
    {
        $shot = self::$story['shots']['year_closed'];
        foreach ($shot['receipts'] as $key => $want) {
            $p = $this->seen('year_closed', "receipt {$key}")['payment'];
            foreach ($want as $field => $value) {
                $this->same("{$key} {$field}", $value, $p[$field]);
            }
        }
        foreach ($shot['notes'] as $key => $want) {
            $n = $this->seen('year_closed', "note {$key}")['note'];
            foreach (['total' => 'total', 'vat' => 'vat', 'patient' => 'patient_total', 'insurer' => 'insurer_total', 'refund' => 'refund_amount'] as $ours => $theirs) {
                $this->same("{$key} {$ours}", $want[$ours], $n[$theirs]);
            }
        }
        foreach ($shot['credit'] as $who => $value) {
            $this->same("credit of {$who}", $value, $this->seen('year_closed', "patient {$who}")['credit']['balance']);
        }
        $this->done();
    }

    public function test_the_shifts_on_the_cashier_page(): void
    {
        $shot = self::$story['shots']['last_day'];
        $page = $this->seen('last_day', 'cashier');
        $open = collect($page['others'])->keyBy('cashier');
        foreach (['SA2' => 'Cashier_a', 'SB2' => 'Cashier_b'] as $key => $who) {
            foreach (['expected', 'cash_in', 'cash_out'] as $field) {
                $this->same("{$key} {$field}", $shot['shifts'][$key][$field], $open[$who]['totals'][$field]);
            }
            foreach (['card', 'transfer'] as $method) {
                $this->same("{$key} {$method}", $shot['shifts'][$key][$method], $open[$who]['totals']['by_method'][$method]);
            }
        }
        $this->sameList('the same drawer on his own page', array_diff_key($open['Cashier_a']['totals'], ['by_method' => 1]), array_diff_key($this->seen('last_day', 'cashier of cashier_a')['shift']['totals'], ['by_method' => 1]));
        $closed = collect($page['previous'])->keyBy('id');
        foreach (['SA0', 'SA1', 'SB1'] as $key) {
            foreach (['expected', 'counted', 'variance'] as $field) {
                $this->same("{$key} {$field}", $shot['shifts'][$key][$field], $closed[self::$ids['shift'][$key]][$field]);
            }
        }
        $this->done();
    }

    public function test_packages_claims_bills_doctors_equipment_and_salaries(): void
    {
        $shot = self::$story['shots']['year_closed'];

        foreach ($shot['packages'] as $key => $want) {
            $p = $this->seen('year_closed', "package {$key}")['package'];
            foreach (['status' => 'status', 'given' => 'used', 'value' => 'value', 'earned' => 'recognized', 'unearned' => 'unearned'] as $ours => $theirs) {
                $this->same("{$key} {$ours}", $want[$ours], $p[$theirs]);
            }
        }
        $this->same('packages tile unearned', array_sum(array_column($shot['packages'], 'unearned')), $this->seen('year_closed', 'packages')['tiles']['unearned']);

        foreach ($shot['claims'] as $key => $want) {
            $page = $this->seen('year_closed', "claim {$key}");
            foreach ($want as $field => $value) {
                $this->same("{$key} {$field}", $value, $page['claim'][$field]);
            }
            foreach ($page['payments'] as $p) {
                $name = array_search($p['id'], self::$ids['claim_payment'], true);
                foreach (['gross' => 'gross', 'tax' => 'withheld', 'net' => 'net', 'status' => 'status'] as $ours => $theirs) {
                    $this->same("{$name} {$ours}", $shot['claim_payments'][$name][$ours], $p[$theirs]);
                }
            }
        }

        foreach ($shot['bills'] as $key => $want) {
            $b = $this->seen('year_closed', "bill {$key}")['bill'];
            foreach (['owed' => 'payable', 'paid' => 'paid', 'left' => 'balance'] as $ours => $theirs) {
                $this->same("bill {$key} {$ours}", $want[$ours], $b[$theirs]);
            }
        }
        $bills = $this->seen('year_closed', 'bills');
        $this->same('owed to suppliers', $shot['payables'], $bills['owed']);
        foreach ($bills['suppliers'] as $s) {
            $this->same("owed to {$s['name']}", array_sum($shot['aging']['suppliers'][strtolower($s['name'])]), $s['owed']);
            $page = $this->seen('year_closed', 'supplier '.strtolower($s['name']));
            $this->same("page of {$s['name']}", $s['owed'], $page['owed']);
            $this->same("last line of {$s['name']}", $s['owed'], end($page['rows'])['balance']);
        }

        $doctors = $this->seen('year_closed', 'doctors');
        foreach ($doctors['doctors'] as $d) {
            $want = $shot['doctors'][strtolower($d['name'])];
            foreach (['earned' => 'earned', 'owed' => 'balance', 'waiting' => 'waiting'] as $ours => $theirs) {
                $this->same("{$d['name']} {$ours}", $want[$ours], $d[$theirs]);
            }
        }
        $owed = array_column($shot['doctors'], 'owed');
        $this->same('all the doctors', $shot['trial']['2010'][1], array_sum($owed));
        $this->same('doctors tile', array_sum(array_filter($owed, fn ($n) => $n > 0)), $doctors['tiles']['we_owe']);      // sami owes the clinic: that is not less owed to layla

        foreach ($shot['assets'] as $key => $want) {
            $a = $this->seen('year_closed', "asset {$key}")['a'];
            $this->same("{$key} status", $want['status'], $a['status']);
            $this->same("{$key} cost", $want['cost'], $a['cost']);
            $this->same("{$key} worn", $want['worn'], $a['accumulated']);
        }
        $assets = $this->seen('year_closed', 'assets');
        $this->same('register cost', $shot['trial']['1300'][0] + $shot['trial']['1310'][0], $assets['tiles']['cost']);
        $this->same('register worn', $shot['trial']['1390'][1], $assets['tiles']['accumulated']);
        $this->same('loan left', $shot['loans']['laser_machine'], $assets['financing']['loans'][0]['outstanding']);

        $run = $this->seen('year_closed', 'payroll');
        foreach ($run['lines'] as $l) {
            foreach (['basic' => 'basic', 'overtime' => 'overtime_pay', 'absence' => 'absence_deduction', 'earnings' => 'gross', 'mine' => 'employee_insurance', 'theirs' => 'employer_insurance', 'tax' => 'income_tax', 'held' => 'fixed_deductions', 'net' => 'net', 'paid' => 'paid_amount'] as $ours => $theirs) {
                $this->same("{$l['name']} {$ours}", $shot['payroll'][strtolower($l['name'])][$ours], $l[$theirs]);
            }
        }
        $this->same('cost of the run', $shot['staff_cost'], $run['run']['employer_cost']);
        $this->done();
    }

    // ── aging and tax ───────────────────────────────────────────────────

    public function test_who_owes_us_and_whom_we_owe(): void
    {
        foreach ([...self::DAYS, 'new_year'] as $day) {
            foreach (self::$story['shots'][$day]['aging'] as $tab => $want) {
                $report = $this->seen($day, "aging {$tab}")['report'];
                $rows = [];
                foreach ($report['rows'] as $r) {
                    $rows[strtolower(explode(' ', $r['party']['name'])[0])] = array_values($r['buckets']);
                }
                $this->sameList("{$day} {$tab}", $want, $rows);
                $this->same("{$day} {$tab} total", array_sum(array_map('array_sum', $want)), $report['total']);
            }
        }
        $this->done();
    }

    public function test_the_vat_return_and_withholding_tax(): void
    {
        foreach (self::DAYS as $day) {
            $want = self::$story['shots'][$day]['tax'];
            $vat = $this->seen($day, 'tax vat')['vat'];
            foreach (['taxable_sales', 'exempt_sales', 'output', 'input', 'paid', 'position'] as $field) {
                $this->same("{$day} {$field}", $want[$field], $vat[$field]);
            }
            $wht = $this->seen($day, 'tax wht')['wht'];
            foreach (['withheld_by_us', 'paid_over', 'we_owe', 'withheld_from_us', 'to_collect'] as $field) {
                $this->same("{$day} {$field}", $want[$field], $wht[$field]);
            }
        }
        $this->done();
    }

    /** docs/AGING_AND_TAX.md: the return shows "sales cancelled or refunded". The VAT of a cancelled package is on it, so its sale must be too. */
    public function test_the_vat_return_counts_a_cancelled_package_in_the_refunded_sales(): void
    {
        $vat = $this->seen('last_day', 'tax vat')['vat'];
        $this->same('sales cancelled or refunded', self::$story['shots']['last_day']['tax']['refunded'], $vat['credit_notes_base']);
        $this->done();
    }

    // ── dashboards ──────────────────────────────────────────────────────

    public function test_the_dashboard_of_the_owner(): void
    {
        foreach (['last_day', 'month_done'] as $day) {
            $shot = self::$story['shots'][$day];
            foreach (['month' => 'month', 'ytd' => 'year'] as $period => $income) {
                $d = $this->seen($day, "dashboard owner {$period}")['dash'];
                $this->same("{$day} {$period} revenue", $shot['income'][$income]['net_revenue'], $d['tiles']['revenue']['value']);
                $this->same("{$day} {$period} profit", $shot['income'][$income]['net_profit'], $d['tiles']['profit']['value']);
                $this->same("{$day} {$period} cash", $shot['cash']['all'], $d['tiles']['cash']['value']);
                $this->same("{$day} {$period} owed", array_sum($shot['receivables']), $d['tiles']['receivables']['value']);
                $this->sameList("{$day} {$period} lines", $shot['income'][$income]['revenue'], array_column($d['by_service'], 'amount', 'code'));
                $this->same("{$day} {$period} money goes", array_sum($shot['income'][$income]['cost']) + array_sum($shot['income'][$income]['opex']), array_sum(array_column($d['money_goes'], 'amount')));
            }
            $d = $this->seen($day, 'dashboard owner month')['dash'];
            $this->sameList("{$day} who pays", $shot['payer_mix'], $d['payer_mix']);
            $trend = collect($d['trend'])->keyBy('month');
            $this->same("{$day} trend revenue", $shot['income']['month']['net_revenue'], $trend['2035-12']['revenue']);
            $this->same("{$day} trend profit", $shot['income']['month']['net_profit'], $trend['2035-12']['profit']);
            foreach ($d['top_doctors'] as $row) {
                if (isset($shot['doctors'][strtolower($row['name'])])) {
                    $this->same("{$day} {$row['name']}", $shot['doctors'][strtolower($row['name'])]['revenue'], $row['revenue']);
                }
            }
        }
        $this->done();
    }

    public function test_the_dashboards_of_the_others(): void
    {
        foreach ([...self::DAYS, 'new_year'] as $day) {
            $shot = self::$story['shots'][$day === 'new_year' ? 'year_closed' : $day];
            $d = $this->seen($day, 'dashboard accountant')['dash'];
            $this->same("{$day} accountant cash", $shot['cash']['all'], $d['tiles']['cash']['value']);
            $this->same("{$day} accountant owed", array_sum($shot['receivables']), $d['tiles']['receivables']['value']);
            $this->same("{$day} accountant payables", $shot['payables'], $d['tiles']['payables']['value']);
            $this->same("{$day} accountant profit", in_array($day, ['last_day', 'month_done'], true) ? $shot['income']['year']['net_profit'] : 0, $d['tiles']['profit']['value']);
            $cash = array_column($d['cash_trend'], 'amount', 'month');
            foreach ($shot['cash_by_month'] as $month => $value) {
                $this->same("{$day} cash of {$month}", $value, $cash[$month] ?? 0);
            }
        }
        $hr = $this->seen('new_year', 'dashboard hr')['dash']['tiles'];
        $this->same('HR on 1 January: people', count(self::$story['shots']['year_closed']['payroll']), $hr['people']['value']);
        $this->same('HR on 1 January: the month', '2035-12', $hr['payroll']['month']);
        $this->same('HR on 1 January: the salaries', 'posted', $hr['payroll']['value']);
        $list = array_column($this->seen('new_year', 'dashboard accountant')['dash']['checklist'], 'done', 'key');
        $this->sameList('the checklist of December on 1 January', ['payroll' => true, 'depreciation' => true, 'commissions' => false, 'shifts' => true, 'claims' => true, 'closed' => true], $list);

        $shot = self::$story['shots']['last_day'];
        $layla = $this->seen('last_day', 'dashboard layla')['dash']['tiles']['earnings'];
        $this->same('doctor earned', $shot['doctors']['layla']['month'], $layla['value']);
        $this->same('doctor owed', $shot['doctors']['layla']['owed'], $layla['owed']);
        $this->same('doctor waiting', $shot['doctors']['layla']['waiting'], $layla['waiting']);
        $manager = $this->seen('last_day', 'dashboard manager')['dash']['tiles'];
        $this->same('manager billed today', $shot['invoices']['I15']['total'], $manager['revenue']['value']);
        $this->same('manager collected today', $shot['receipts']['R18']['amount'], $manager['collected']['value']);
        $owed = $shot['invoices']['I15']['due'] + $shot['invoices']['ob_omar']['due'];
        $this->same('manager unpaid', $owed, $manager['unpaid']['amount']);
        $this->same('front desk unpaid', $owed, $this->seen('last_day', 'dashboard cashier_a')['dash']['tiles']['unpaid']['amount']);
        $this->done();
    }

    /** docs/AGING_AND_TAX.md D-10: what the clinic pays is VAT on sales minus VAT on purchases. The tax page and the dashboard speak of the same debt. */
    public function test_vat_payable_on_the_accountant_dashboard_is_what_the_tax_page_says(): void
    {
        $this->same('31 December', self::$story['shots']['last_day']['tax']['position'], $this->seen('last_day', 'dashboard accountant')['dash']['tiles']['vat']['value']);
        $this->done();
    }

    public function test_only_doctors_are_listed_as_doctors(): void
    {
        $this->sameList('dashboard of the owner', array_map(fn ($d) => 1, self::$story['shots']['last_day']['doctors']), collect($this->seen('last_day', 'dashboard owner month')['dash']['top_doctors'])->mapWithKeys(fn ($d) => [strtolower($d['name']) => 1])->all());
        $this->sameList('report, by doctor', array_map(fn ($d) => 1, self::$story['shots']['last_day']['doctors']), collect($this->block('last_day', 'revenue', 'by_doctor')['rows'])->mapWithKeys(fn ($d) => [strtolower($d['name']) => 1])->all());
        $this->done();
    }

    // ── reports ─────────────────────────────────────────────────────────

    public function test_the_reports(): void
    {
        foreach (['last_day', 'month_done'] as $day) {
            $shot = self::$story['shots'][$day];
            $want = $shot['report']['month'];
            $this->same("{$day} net revenue", $shot['income']['month']['net_revenue'], $this->kpi($day, 'revenue', 'net_revenue')['value']);
            $this->same("{$day} invoices", $want['invoices'], $this->kpi($day, 'revenue', 'invoices')['value']);
            $this->same("{$day} average invoice", $want['average'], $this->kpi($day, 'revenue', 'average_invoice')['value']);
            $this->sameList("{$day} by line", array_values($shot['income']['month']['revenue']), array_values(collect($this->block($day, 'revenue', 'by_line')['rows'])->pluck('amount')->all()), sorted: true);
            foreach (['by_doctor' => 'invoices', 'by_service' => 'qty', 'by_branch' => 'invoices'] as $block => $count) {
                foreach ($this->block($day, 'revenue', $block)['rows'] as $row) {
                    $name = strtolower($row['name']);
                    if ($name === 'lab') {
                        continue;       // its own test: test_only_doctors_are_listed_as_doctors
                    }
                    $this->same("{$day} {$block} {$name} count", $want[$block][$name][0] ?? null, $row[$count]);
                    $this->same("{$day} {$block} {$name}", $want[$block][$name][1] ?? null, $row['revenue']);
                }
            }
            foreach ($this->block($day, 'revenue', 'by_insurer')['rows'] as $row) {
                $this->same("{$day} insurer {$row['name']}", $want['by_insurer'][strtolower($row['name'])][1], $row['share']);
            }
            foreach ($this->block($day, 'patients', 'top_spenders')['rows'] as $row) {
                $this->same("{$day} spent by {$row['name']}", $want['by_patient'][strtolower(explode(' ', $row['name'])[0])][1], $row['spend']);
            }
            $this->same("{$day} owed now", $shot['receivables']['patients'], $this->kpi($day, 'patients', 'owed_now')['value']);
            foreach (['collected' => 'collected', 'refunds' => 'refunds', 'shifts' => 'shifts', 'variance' => 'variance'] as $kpi => $field) {
                $this->same("{$day} {$kpi}", $want[$field], $this->kpi($day, 'cash', $kpi)['value']);
            }
            $days = $this->block($day, 'cash', 'collected_day');
            $this->sameList("{$day} collected by day", $want['by_day'], array_filter(array_combine($days['labels'], $days['series'][0]['data'])));
            foreach ($this->block($day, 'cash', 'methods')['items'] as $m) {
                $this->same("{$day} {$m['key']}", $want['by_method'][substr($m['key'], 2)], $m['value']);
            }
            foreach (['claimed' => 'claimed', 'paid' => 'claims_paid', 'rejected' => 'rejected'] as $kpi => $field) {
                $this->same("{$day} claims {$kpi}", $want[$field], $this->kpi($day, 'insurance', $kpi)['value']);
            }
            $this->same("{$day} staff cost", $shot['staff_cost'], $this->kpi($day, 'people', 'payroll_cost')['value']);
            $this->same("{$day} commissions", $shot['income']['month']['cost']['5100'], $this->kpi($day, 'people', 'commissions')['value']);
        }
        $this->done();
    }

    /** What the clinic brought with it on 1 November is not a sale of November. The month before is the column "before" of December's report. */
    public function test_opening_balances_are_not_sales_in_the_reports(): void
    {
        $want = self::$story['shots']['last_day']['report']['before'];
        $this->same('invoices of November', $want['invoices'], $this->kpi('last_day', 'revenue', 'invoices')['prior']);
        $this->same('average invoice of November', $want['average'], $this->kpi('last_day', 'revenue', 'average_invoice')['prior']);
        $this->done();
    }

    public function test_opening_advances_are_not_money_collected_in_the_reports(): void
    {
        $want = self::$story['shots']['last_day']['report']['before'];
        $this->same('collected in November', $want['collected'], $this->kpi('last_day', 'cash', 'collected')['prior']);
        $november = $this->seen('last_day', 'report cash of November')['report'];
        $by = collect($november['blocks'])->keyBy('key');
        $this->same('the methods add up to what was collected', collect($by['summary']['items'])->keyBy('key')['collected']['value'], array_sum(array_column($by['methods']['items'], 'value')));
        $this->done();
    }

    // ── the same number in two places ───────────────────────────────────

    /** docs/FIXED_ASSETS.md: how late we are follows each installment on its own due date. */
    public function test_overdue_on_the_bills_page_is_overdue_on_the_aging_page(): void
    {
        $late = array_sum(array_map(fn ($b) => array_sum(array_slice($b, 1)), self::$story['shots']['last_day']['aging']['suppliers']));
        $this->same('aging', $late, $this->seen('last_day', 'aging suppliers')['report']['late']);
        $this->same('needs attention', $late, collect($this->seen('last_day', 'dashboard owner month')['dash']['attention'])->keyBy('key')['bills_due']['amount']);
        $this->same('bills page', $late, $this->seen('last_day', 'bills')['late']);
        $this->done();
    }

    /** docs/AUDITOR_AREA.md: a red check means the books and the documents disagree. Here they agree, so every check is green. */
    public function test_every_books_check_is_green(): void
    {
        foreach ([...self::DAYS, 'new_year'] as $day) {
            foreach ($this->seen($day, 'checks')['report']['checks'] as $c) {
                if (! $c['ok']) {
                    self::$notes[] = "{$day} {$c['key']}: the books say {$c['ledger']}, the documents {$c['other']}";
                }
            }
        }
        $this->done();
    }

    // ── files ───────────────────────────────────────────────────────────

    public function test_the_numbers_in_the_excel_files(): void
    {
        $shot = self::$story['shots']['year_closed'];

        $rows = $this->sheet('trial')[0];
        foreach ($shot['trial'] as $code => [$debit, $credit]) {
            $row = collect($rows)->first(fn ($r) => str_starts_with((string) ($r[0] ?? ''), "{$code} "));
            $this->same("trial {$code} debit", $debit, $row[1] ?? null);
            $this->same("trial {$code} credit", $credit, $row[2] ?? null);
        }
        $rows = collect($this->sheet('ledger')[0])->keyBy(fn ($r) => (string) ($r[0] ?? ''));
        foreach ($shot['ledger'] as $code => $want) {
            foreach ([2, 3, 4, 5] as $i => $column) {
                $this->same("ledger {$code} column {$column}", abs($want[$i]), abs((float) ($rows[$code][$column] ?? 0)));
            }
        }
        foreach ($shot['aging'] as $tab => $parties) {
            $rows = collect($this->sheet("aging {$tab}")[0])->keyBy(fn ($r) => strtolower(explode(' ', (string) ($r[0] ?? ''))[0]));
            foreach ($parties as $name => $bands) {
                $this->sameList("aging {$tab} {$name}", [...$bands, array_sum($bands)], array_slice($rows[$name] ?? [], 1, 6));
            }
        }
        $rows = $this->sheet('bills')[0];
        foreach ($shot['bills'] as $key => $want) {
            $number = $this->seen('year_closed', "bill {$key}")['bill']['number'];
            $row = collect($rows)->first(fn ($r) => str_starts_with((string) ($r[0] ?? ''), $number)) ?? [];
            $this->sameList("bills {$key}", [$want['owed'], $want['paid'], $want['left']], array_values(array_filter($row, fn ($v) => is_float($v))));
        }
        $numbers = array_merge(...array_map(fn ($r) => array_values(array_filter($r, 'is_float')), $this->sheet('expenses')[0]));
        $this->same('expenses', 1140 + 228 + 40 + 450.55 + 600 + 75, array_sum($numbers));

        $vat = collect($this->sheet('vat')[0])->filter(fn ($r) => isset($r[1]) && is_float($r[1]))->pluck(1)->all();
        foreach (['taxable_sales', 'exempt_sales', 'output', 'input', 'position'] as $field) {
            $this->assertContains($shot['tax'][$field], $vat, "the VAT file has {$field}");
        }

        [, $pl, $bs, $cf] = $this->sheet('statements');
        $value = fn (array $sheet, string $label) => collect($sheet)->last(fn ($r) => ($r[0] ?? null) === $label && isset($r[1]))[1] ?? null;
        $this->same('file net revenue', $shot['income']['month']['net_revenue'], $value($pl, __('ui.st_net_revenue')));
        $this->same('file net profit', $shot['income']['month']['net_profit'], $value($pl, __('ui.st_net_profit')));
        $this->assertContains($shot['balance']['assets'], $this->numbers($bs), 'what we own');
        $this->assertContains($shot['balance']['liabilities'], $this->numbers($bs), 'what we owe');
        $this->same('file closing cash', $shot['cash_flow']['month']['closing_cash'], $value($cf, __('ui.st_close_cash')));
        $this->same('file net change', $shot['cash_flow']['month']['net_change'], $value($cf, __('ui.st_net_change')));

        $sold = array_merge(...$this->sheet('report revenue'));
        foreach (self::$story['shots']['month_done']['report']['month']['by_service'] as $service => [$qty, $money]) {
            $row = collect($sold)->first(fn ($r) => strtolower((string) ($r[0] ?? '')) === $service) ?? [];
            $this->assertContains($money, array_map(fn ($v) => is_float($v) ? round($v, 2) : $v, $row), "the revenue file has {$service}");
        }
        $this->done();
    }

    public function test_the_numbers_in_the_data_export(): void
    {
        $shot = self::$story['shots']['year_closed'];
        $csv = $this->csvFiles(self::$files['export']);

        $entries = collect($csv['journal_entries.csv'])->keyBy('id');
        $codes = collect($csv['accounts.csv'])->pluck('code', 'id');
        $sum = [];
        foreach ($csv['journal_lines.csv'] as $l) {
            $this->assertTrue($entries->has($l['journal_entry_id']));
            $code = $codes[$l['account_id']] ?? $l['account_id'];
            $sum[$code] = round(($sum[$code] ?? 0) + (float) $l['debit'] - (float) $l['credit'], 2);
        }
        $this->sameList('balances from the exported lines', array_map(fn ($t) => $t[0] - $t[1], $shot['trial']), array_filter($sum, fn ($v) => abs($v) > 0.001));

        $issued = collect($csv['invoices.csv'])->keyBy('id');
        foreach ($shot['invoices'] as $key => $want) {
            $row = $issued[self::$ids['invoice'][$key]];
            $this->same("exported {$key}", $want['total'], (float) $row['total']);
            $this->same("exported {$key} status", $want['status'], $row['status']);
        }
        $this->same('exported receipts', self::$story['shots']['month_done']['report']['month']['collected'] + self::$story['shots']['month_done']['report']['before']['collected'],
            collect($csv['payments.csv'])->filter(fn ($p) => $p['status'] === 'posted' && in_array($p['type'], ['payment', 'advance'], true) && ! (int) ($p['is_opening'] ?? 0))->sum(fn ($p) => (float) $p['amount']));
        $this->done();
    }

    // ── guards ──────────────────────────────────────────────────────────

    /** A new place in app/ that puts an entry in the books needs an event in the month, with its expected lines in make.py. */
    public function test_every_place_that_posts_or_reverses_an_entry_has_an_event_in_the_month(): void
    {
        $missing = [];
        $all = self::placesThatPost(app_path());
        $this->assertGreaterThan(20, count($all), 'the search still finds the places');
        foreach ($all as [$file, $function, $from, $to]) {
            $used = false;
            for ($line = $from; $line <= $to; $line++) {
                $used = $used || isset(self::$used["{$file}:{$line}:{$function}"]);
            }
            if (! $used) {
                $missing[] = "{$file}:{$from} JournalService::{$function}";
            }
        }
        $this->assertSame([], $missing, 'no event of the golden month goes through here');
    }

    public function test_the_search_for_places_that_post_misses_no_way_of_writing_it(): void
    {
        $code = "<?php\nnamespace X;\nuse App\\Services\\JournalService;\n// JournalService::post( in a comment\n\$a = 'JournalService::post(';\nJournalService::post(\n  f(1),\n  2\n);\n\\App\\Services\\JournalService::reverse(\$e, 'x');\nJournalService :: post (1);\n\$f = [JournalService::class, 'post'];\nJournalService::other();\n";
        $this->assertSame([['post', 6, 9], ['reverse', 10, 10], ['post', 11, 11]], self::callsIn($code));
        $this->assertTrue(method_exists(JournalService::class, 'post') && method_exists(JournalService::class, 'reverse'));

        // called in another way, the search would not see it: nobody does
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $text = file_get_contents($file->getPathname());
            $this->assertSame(0, preg_match('/JournalService::class\s*[,)]|use\s+App\\\\Services\\\\JournalService\s+as\b/', $text), $file->getPathname().' calls it in a way the search does not see');
            if (! str_ends_with($file->getPathname(), 'JournalService.php')) {
                $this->assertSame(0, preg_match('/JournalEntry::(withoutGlobalScopes\(\)->)?(query\(\)->)?(create|insert|forceCreate)\s*\(/', $text), $file->getPathname().' writes an entry without JournalService');
            }
        }
    }
}
