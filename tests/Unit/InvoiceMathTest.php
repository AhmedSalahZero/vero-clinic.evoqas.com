<?php

namespace Tests\Unit;

use App\Support\InvoiceMath;
use App\Support\InvoicePosting;
use App\Support\JournalMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/**
 * The money of an invoice and its journal entry against the hand-worked sheet (tests/Fixtures/invoice_cases.json)
 * that the finance expert confirms. No database.
 */
class InvoiceMathTest extends TestCase
{
    private function calculate(array $case): array
    {
        $lines = array_map(fn ($l) => ['amount' => $l['quantity'] * $l['price'], 'taxable' => $l['taxable'], 'covered' => $l['covered']], $case['lines']);

        return InvoiceMath::calculate($lines, (float) Fixtures::load('invoice_cases')['vat_rate'], $case['discount'], $case['copay'] === null ? null : (float) $case['copay'], (float) $case['wht_rate']);
    }

    public function test_every_invoice_comes_to_what_the_sheet_says(): void
    {
        foreach (Fixtures::load('invoice_cases')['cases'] as $case) {
            $calc = $this->calculate($case);

            foreach ($case['expect'] as $field => $expected) {
                $this->assertEqualsWithDelta($expected, $calc[$field], 0.001, "{$case['name']} — {$field}");
            }
        }
    }

    public function test_every_invoice_makes_the_journal_entry_the_sheet_says(): void
    {
        foreach (Fixtures::load('invoice_cases')['cases'] as $case) {
            $calc  = $this->calculate($case);
            $lines = array_map(fn ($l) => ['category' => $l['category'], 'amount' => $l['quantity'] * $l['price']], $case['lines']);
            $entry = InvoicePosting::lines($lines, $calc);

            $this->assertSame(count($case['entry']), count($entry), "{$case['name']} — number of lines: ".json_encode($entry));

            foreach ($case['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], "{$case['name']} — line {$i} account");
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001, "{$case['name']} — {$account} debit");
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001, "{$case['name']} — {$account} credit");
            }

            if ($entry !== []) {
                $this->assertNull(JournalMath::problem($entry), "{$case['name']} — the entry must balance");
            }
        }
    }

    public function test_the_two_shares_always_add_up_to_the_total_and_the_entry_always_balances(): void
    {
        foreach ([[333, 20], [1234.56, 15], [99.99, 33.33], [1, 50], [7, 12.5], [100000, 7.5]] as [$amount, $copay]) {
            foreach ([0, 10, 25.5] as $discount) {
                $calc = InvoiceMath::calculate([['amount' => $amount, 'taxable' => true, 'covered' => true]], 14, ['type' => 'percent', 'value' => $discount], (float) $copay, 1);

                $this->assertEqualsWithDelta($calc['total'], $calc['patient'] + $calc['insurer'], 0.001, "{$amount} @ {$copay}%, discount {$discount}%");
                $entry = InvoicePosting::lines([['category' => 'cons', 'amount' => $amount]], $calc);
                $this->assertNull(JournalMath::problem($entry), "{$amount} @ {$copay}%, discount {$discount}% must balance");
            }
        }
    }

    public function test_a_discount_is_shared_out_to_the_cent(): void
    {
        $calc = InvoiceMath::calculate([
            ['amount' => 100, 'taxable' => false], ['amount' => 100, 'taxable' => false], ['amount' => 100, 'taxable' => false],
        ], 14, ['type' => 'amount', 'value' => 10]);

        $this->assertEqualsWithDelta(10.00, array_sum(array_column($calc['lines'], 'discount')), 0.0001, 'the shares add up to the discount exactly');
        $this->assertEqualsWithDelta(3.33, $calc['lines'][0]['discount'], 0.0001);
        $this->assertEqualsWithDelta(3.34, $calc['lines'][2]['discount'], 0.0001, 'the last line takes the cent left over');
    }

    public function test_a_discount_can_never_be_more_than_the_invoice(): void
    {
        $this->assertSame(0.0, InvoiceMath::discountAmount(0, 'percent', 10));
        $this->assertSame(0.0, InvoiceMath::discountAmount(450, 'percent', 0));
        $this->assertSame(450.0, InvoiceMath::discountAmount(450, 'percent', 150), 'over 100% is 100%');
        $this->assertSame(450.0, InvoiceMath::discountAmount(450, 'amount', 9999), 'an amount is capped at the subtotal');
        $this->assertSame(45.0, InvoiceMath::discountAmount(450, 'percent', 10));
        $this->assertSame(10.0, InvoiceMath::discountPercent(450, 45));
        $this->assertSame(0.0, InvoiceMath::discountPercent(0, 45));
    }

    public function test_an_invoice_in_another_currency(): void
    {
        $this->assertSame(20.0, InvoiceMath::toForeign(1000, 50));          // EGP 1,000 at 50 = USD 20
        $this->assertSame(32.26, InvoiceMath::toForeign(1000, 31));         // rounds to the cent
        $this->assertSame(5200.0, InvoiceMath::toMain(100, 52));
        $this->assertSame(0.0, InvoiceMath::toForeign(1000, 0), 'no rate, no amount');
    }
}
