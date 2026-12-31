<?php

namespace Tests\Unit;

use App\Support\JournalMath;
use App\Support\PaymentMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** What a payment settles and how it is posted, against the hand-worked sheet (tests/Fixtures/payment_cases.json). No database. */
class PaymentMathTest extends TestCase
{
    public function test_every_payment_settles_and_posts_as_the_sheet_says(): void
    {
        $fx = Fixtures::load('payment_cases');

        foreach ($fx['cases'] as $case) {
            $r = PaymentMath::settle((float) $case['amount'], $case['currency'], (float) $case['rate'], $fx['main'], $case['invoice_currency'], (float) $case['invoice_rate']);

            $this->assertEqualsWithDelta($case['received'], $r['received'], 0.001, $case['name'].' — received');
            $this->assertEqualsWithDelta($case['cleared'], $r['cleared'], 0.001, $case['name'].' — cleared');
            $this->assertEqualsWithDelta($case['fx'], $r['fx'], 0.001, $case['name'].' — exchange difference');

            $entry = PaymentMath::lines($case['method'], $r['received'], $r['cleared'], $r['fx']);
            $this->assertSame(count($case['entry']), count($entry), $case['name'].' — lines: '.json_encode($entry));

            foreach ($case['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], "{$case['name']} — line {$i}");
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001, "{$case['name']} — {$account} debit");
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001, "{$case['name']} — {$account} credit");
            }

            $this->assertNull(JournalMath::problem($entry), $case['name'].' — the entry must balance');
        }
    }

    public function test_cash_goes_to_the_drawer_and_everything_else_to_the_bank(): void
    {
        $this->assertSame('1000', PaymentMath::moneyAccount('cash'));

        foreach (['card', 'wallet', 'transfer'] as $method) {
            $this->assertSame('1010', PaymentMath::moneyAccount($method), $method);
        }
    }

    public function test_the_entry_balances_for_any_amount_and_rate(): void
    {
        foreach ([[100, 52, 50], [37.5, 48.3, 50], [1, 50, 50], [999.99, 31.07, 30.5]] as [$amount, $payRate, $invoiceRate]) {
            $r = PaymentMath::settle($amount, 'USD', $payRate, 'EGP', 'USD', $invoiceRate);

            $this->assertNull(JournalMath::problem(PaymentMath::lines('cash', $r['received'], $r['cleared'], $r['fx'])), "{$amount} at {$payRate} vs {$invoiceRate}");
        }
    }

    public function test_an_amount_equal_to_what_is_due_in_that_currency_settles_exactly_what_is_due(): void
    {
        // [amount, day rate, invoice currency, invoice rate, due] => [received, cleared, exchange difference]
        foreach ([
            'the printed amount'          => [[20.62, 48.5, 'USD', 48.5, 1000.0], [1000.07, 1000.0, 0.07]],
            'on a day with another rate'  => [[20.62, 50.0, 'USD', 48.5, 1000.0], [1031.0, 1000.0, 31.0]],
            'rounded down'                => [[20.83, 48.0, 'EGP', 1.0, 1000.0], [999.84, 1000.0, -0.16]],
            'a round amount'              => [[20.0, 48.5, 'USD', 48.5, 970.0], [970.0, 970.0, 0.0]],
            'a part'                      => [[20.0, 48.5, 'USD', 48.5, 1000.0], [970.0, 970.0, 0.0]],
            'a cent more is not the same' => [[20.63, 48.5, 'USD', 48.5, 1000.0], [1000.56, 1000.56, 0.0]],
        ] as $case => [[$amount, $rate, $currency, $invoiceRate, $due], $expected]) {
            $this->assertEquals($expected, array_values(PaymentMath::settle($amount, 'USD', $rate, 'EGP', $currency, $invoiceRate, $due)), $case);
        }
    }
}
