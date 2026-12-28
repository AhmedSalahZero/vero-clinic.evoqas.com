<?php

namespace Tests\Unit;

use App\Support\JournalMath;
use App\Support\NegativeGuard;
use App\Support\PayablesMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** Supplier bills, expenses, payments and the never-negative rule against the hand-worked sheets (payables_cases.json, negative_guard_cases.json). No database. */
class PayablesMathTest extends TestCase
{
    private function rows(array $lines): array
    {
        return array_map(fn ($l) => [$l['account'], (float) $l['debit'], (float) $l['credit']], $lines);
    }

    private function expected(array $rows): array
    {
        return array_map(fn ($l) => [$l[0], (float) $l[1], (float) $l[2]], $rows);
    }

    public function test_a_bill_adds_up_and_its_entry_is_the_one_on_the_sheet(): void
    {
        foreach (Fixtures::load('payables_cases')['bills'] as $c) {
            $m = PayablesMath::bill($c['lines'], $c['vat_rate'], $c['wht_rate']);

            foreach (['net', 'vat', 'wht', 'payable'] as $k) {
                $this->assertEqualsWithDelta($c[$k], $m[$k], 0.001, "{$c['why']} ({$k})");
            }

            $lines = PayablesMath::billLines($c['accounts'], $m['vat'], $m['wht'], $m['payable']);
            $this->assertEquals($this->expected($c['entry']), $this->rows($lines), $c['why']);
            $this->assertNull(JournalMath::problem($lines), $c['why']);
        }
    }

    public function test_unpaid_part_paid_and_paid(): void
    {
        foreach (Fixtures::load('payables_cases')['statuses'] as $c) {
            $this->assertSame($c['status'], PayablesMath::status($c['payable'], $c['paid']));
            $this->assertEqualsWithDelta($c['balance'], PayablesMath::balance($c['payable'], $c['paid']), 0.001);
        }
    }

    public function test_an_expense_and_a_supplier_payment_balance(): void
    {
        $sheet = Fixtures::load('payables_cases');

        foreach ($sheet['expenses'] as $c) {
            $lines = PayablesMath::expenseLines($c['account'], $c['net'], $c['vat'], $c['from']);
            $this->assertEquals($this->expected($c['entry']), $this->rows($lines), $c['why']);
            $this->assertNull(JournalMath::problem($lines), $c['why']);
        }
        foreach ($sheet['payments'] as $c) {
            $lines = PayablesMath::paymentLines($c['amount'], $c['from']);
            $this->assertEquals($this->expected($c['entry']), $this->rows($lines), $c['why']);
            $this->assertNull(JournalMath::problem($lines), $c['why']);
        }
    }

    public function test_cash_and_bank_never_go_negative_even_for_a_payment_dated_in_the_past(): void
    {
        foreach (Fixtures::load('negative_guard_cases')['cases'] as $c) {
            $r = NegativeGuard::problem((float) $c['balance'], (float) $c['amount'], $c['date'], $c['later']);

            if ($c['result'] === null) {
                $this->assertNull($r, $c['why']);
                continue;
            }
            $this->assertNotNull($r, $c['why']);
            $this->assertSame($c['result']['date'], $r['date'], $c['why']);
            $this->assertEqualsWithDelta($c['result']['available'], $r['available'], 0.001, $c['why']);
        }
    }
}
