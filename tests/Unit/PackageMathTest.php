<?php

namespace Tests\Unit;

use App\Support\JournalMath;
use App\Support\PackageMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** Prepaid packages against the hand-worked sheet (tests/Fixtures/package_cases.json). No database. */
class PackageMathTest extends TestCase
{
    public function test_each_session_moves_its_share_of_the_value_to_revenue_and_they_add_up_to_the_value(): void
    {
        foreach (Fixtures::load('package_cases')['recognition'] as $c) {
            $sum = 0.0;

            foreach ($c['sessions'] as $i => $expected) {
                $value = PackageMath::sessionValue($c['total'], (float) $c['value'], $i);
                $this->assertEqualsWithDelta($expected, $value, 0.001, ($c['why'] ?? json_encode($c)).' — session '.($i + 1));
                $sum += $value;
            }

            $this->assertEqualsWithDelta($c['value'], $sum, 0.0001, 'all the sessions together are the value');
            $this->assertEqualsWithDelta($c['value'], PackageMath::recognized($c['total'], (float) $c['value'], $c['total']), 0.0001);
            $this->assertSame(0.0, PackageMath::recognized($c['total'], (float) $c['value'], 0));
        }
    }

    public function test_a_line_of_several_packages_becomes_one_package_each_and_adds_up(): void
    {
        foreach (Fixtures::load('package_cases')['split_units'] as $c) {
            $units = PackageMath::splitUnits((float) $c['amount'], (float) $c['discount'], (float) $c['vat'], $c['quantity']);

            $this->assertCount(count($c['units']), $units);
            foreach ($c['units'] as $i => [$amount, $discount, $vat]) {
                $this->assertEqualsWithDelta($amount, $units[$i]['amount'], 0.001, json_encode($c));
                $this->assertEqualsWithDelta($discount, $units[$i]['discount'], 0.001);
                $this->assertEqualsWithDelta($vat, $units[$i]['vat'], 0.001);
            }

            $this->assertEqualsWithDelta($c['amount'], array_sum(array_column($units, 'amount')), 0.0001);
            $this->assertEqualsWithDelta($c['discount'], array_sum(array_column($units, 'discount')), 0.0001);
            $this->assertEqualsWithDelta($c['vat'], array_sum(array_column($units, 'vat')), 0.0001);
        }
    }

    public function test_sessions_follow_payments_when_the_rule_is_on(): void
    {
        foreach (Fixtures::load('package_cases')['paid_fraction'] as $c) {
            $this->assertEqualsWithDelta($c['fraction'], PackageMath::paidFraction((float) $c['share'], (float) $c['paid'], (float) $c['credited']), 0.0001, $c['why'] ?? json_encode($c));
        }

        foreach (Fixtures::load('package_cases')['allowed'] as $c) {
            $this->assertSame($c['allowed'], PackageMath::sessionsAllowed($c['total'], (float) $c['fraction'], $c['need']), $c['why'] ?? json_encode($c));
        }
    }

    public function test_a_session_posts_the_unearned_value_to_the_revenue_of_its_category(): void
    {
        foreach (Fixtures::load('package_cases')['session_entries'] as $c) {
            $entry = PackageMath::sessionLines($c['category'], (float) $c['value']);

            foreach ($c['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], json_encode($c));
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001);
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001);
            }
            $this->assertNull(JournalMath::problem($entry));
        }
    }

    public function test_cancelling_gives_back_what_was_paid_for_the_sessions_not_given(): void
    {
        foreach (Fixtures::load('package_cases')['cancel'] as $c) {
            $r = PackageMath::cancel((float) $c['value'], (float) $c['discount'], (float) $c['vat'], (float) $c['recognized']);

            $this->assertEqualsWithDelta($c['unused'], $r['unused'], 0.001, $c['name'].' — unused');
            $this->assertEqualsWithDelta($c['discount_share'], $r['discount'], 0.001, $c['name'].' — discount share');
            $this->assertEqualsWithDelta($c['vat_share'], $r['vat'], 0.001, $c['name'].' — VAT share');
            $this->assertEqualsWithDelta($c['credit'], $r['credit'], 0.001, $c['name'].' — credit');

            $entry = PackageMath::cancelLines($r['discount'], $r['vat']);
            $this->assertSame(count($c['entry']), count($entry), $c['name'].' — '.json_encode($entry));
            foreach ($c['entry'] as $i => [$account, $debit, $credit]) {
                $this->assertSame($account, $entry[$i]['account'], "{$c['name']} — line {$i}");
                $this->assertEqualsWithDelta($debit, $entry[$i]['debit'], 0.001, "{$c['name']} — {$account} debit");
                $this->assertEqualsWithDelta($credit, $entry[$i]['credit'], 0.001, "{$c['name']} — {$account} credit");
            }
            if ($entry !== []) {
                $this->assertNull(JournalMath::problem($entry), $c['name'].' must balance');
            }
        }
    }

    public function test_the_package_account_is_the_patient_credits_account(): void
    {
        $this->assertSame('2300', \App\Support\InvoicePosting::PACKAGES);
        $this->assertSame('2300', \App\Support\InvoicePosting::REVENUE['pkg']);
    }
}
