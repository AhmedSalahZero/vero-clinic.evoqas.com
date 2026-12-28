<?php

namespace Tests\Unit;

use App\Support\FundingMath;
use Tests\Fixtures\Fixtures;
use Tests\TestCase;

/** How an asset purchase is paid for, against the hand-worked sheet tests/Fixtures/funding_cases.json. No database. */
class FundingMathTest extends TestCase
{
    private function rows(array $lines): array
    {
        return array_map(fn ($l) => [$l['account'], $l['debit'], $l['credit']], $lines);
    }

    public function test_payment_plans_turn_into_amounts_and_due_dates_or_are_refused(): void
    {
        foreach (Fixtures::load('funding_cases')['plans'] as $c) {
            $got = FundingMath::plan($c['total'], $c['rows']);

            $this->assertSame($c['problem'], $got['problem'], $c['name'].' — problem');
            $this->assertCount(count($c['out']), $got['rows'], $c['name']);
            foreach ($c['out'] as $i => [$date, $amount]) {
                $this->assertSame($date, $got['rows'][$i]['due_date'], $c['name'].' — date '.$i);
                $this->assertEqualsWithDelta($amount, $got['rows'][$i]['amount'], 0.001, $c['name'].' — amount '.$i);
            }
        }
    }

    public function test_equal_installments_split_evenly_and_follow_the_dates(): void
    {
        foreach (Fixtures::load('funding_cases')['equal'] as $c) {
            $got = FundingMath::equalRows($c['total'], $c['count'], $c['first'], $c['unit'], $c['every']);

            foreach ($c['out'] as $i => [$date, $amount]) {
                $this->assertSame($date, $got[$i]['due_date'], $c['name'].' — date '.$i);
                $this->assertEqualsWithDelta($amount, $got[$i]['amount'], 0.001, $c['name'].' — amount '.$i);
            }
            $this->assertEqualsWithDelta($c['total'], array_sum(array_column($got, 'amount')), 0.001, $c['name'].' — adds up');
        }
    }

    public function test_what_is_paid_goes_to_the_oldest_installment_first(): void
    {
        foreach (Fixtures::load('funding_cases')['allocate'] as $c) {
            $got = FundingMath::allocate($c['amounts'], $c['paid']);

            foreach ($c['out'] as $i => [$amount, $paid, $remaining]) {
                $this->assertEqualsWithDelta($amount, $got[$i]['amount'], 0.001, $c['name']);
                $this->assertEqualsWithDelta($paid, $got[$i]['paid'], 0.001, $c['name'].' — paid '.$i);
                $this->assertEqualsWithDelta($remaining, $got[$i]['remaining'], 0.001, $c['name'].' — remaining '.$i);
            }
        }
    }

    public function test_loan_repayment_rows_must_add_up_to_the_loan(): void
    {
        foreach (Fixtures::load('funding_cases')['loan_rows'] as $c) {
            $got = FundingMath::loanRows($c['loan'], $c['rows']);

            $this->assertSame($c['problem'], $got['problem'], $c['name']);
            $this->assertEqualsWithDelta($c['principal'], $got['principal'], 0.001, $c['name'].' — principal');
            $this->assertEqualsWithDelta($c['interest'], $got['interest'], 0.001, $c['name'].' — interest');
        }
    }

    public function test_equal_loan_repayments(): void
    {
        foreach (Fixtures::load('funding_cases')['equal_loan'] as $c) {
            $got = FundingMath::equalLoanRows($c['loan'], $c['interest'], $c['count'], $c['first'], $c['every']);

            foreach ($c['out'] as $i => [$date, $principal, $interest]) {
                $this->assertSame($date, $got[$i]['due_date'], $c['name']);
                $this->assertEqualsWithDelta($principal, $got[$i]['principal'], 0.001, $c['name'].' — principal '.$i);
                $this->assertEqualsWithDelta($interest, $got[$i]['interest'], 0.001, $c['name'].' — interest '.$i);
            }
        }
    }

    public function test_the_entries_follow_the_sheet_and_always_balance(): void
    {
        $sheet = Fixtures::load('funding_cases');

        foreach ($sheet['purchase'] as $c) {
            $lines = FundingMath::purchaseLines($c['category'], $c['cost'], $c['now'], $c['from'], $c['credit'], $c['loan']);
            $this->assertEquals($c['lines'], $this->rows($lines), $c['name']);
            $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001, $c['name'].' — balances');
        }
        foreach ($sheet['loan_payment'] as $c) {
            $lines = FundingMath::loanPaymentLines($c['principal'], $c['interest'], $c['from']);
            $this->assertEquals($c['lines'], $this->rows($lines), $c['name']);
            $this->assertEqualsWithDelta(array_sum(array_column($lines, 'debit')), array_sum(array_column($lines, 'credit')), 0.001, $c['name'].' — balances');
        }
    }

    public function test_months_never_overflow(): void
    {
        $this->assertSame('2027-02-28', FundingMath::addMonths('2027-01-31', 1));
        $this->assertSame('2028-02-29', FundingMath::addMonths('2028-01-31', 1));
        $this->assertSame('2027-01-15', FundingMath::addMonths('2026-12-15', 1));
        $this->assertSame('2027-12-15', FundingMath::addMonths('2026-12-15', 12));
        $this->assertSame('2026-12-10', FundingMath::addDays('2026-11-10', 30));
    }
}
