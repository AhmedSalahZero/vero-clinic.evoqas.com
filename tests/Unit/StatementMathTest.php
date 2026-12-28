<?php

namespace Tests\Unit;

use App\Support\StatementMath;
use PHPUnit\Framework\TestCase;

/** The three statements against the hand-worked sheet in tests/Fixtures/statement_cases.json. */
class StatementMathTest extends TestCase
{
    private function sheet(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/statement_cases.json'), true);
    }

    public function test_profit_and_loss_matches_the_sheet(): void
    {
        foreach ($this->sheet()['income'] as $c) {
            $r = StatementMath::income($c['rows']);
            $this->assertEqualsWithDelta($c['revenue'], $r['revenue']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['discounts'], $r['discounts']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['net_revenue'], $r['net_revenue'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['cost'], $r['cost']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['gross_profit'], $r['gross_profit'], 0.001, $c['why']);
            $this->assertEquals($c["gross_margin"], $r["gross_margin"], $c["why"]);
            $this->assertEqualsWithDelta($c['opex'], $r['opex']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['operating_profit'], $r['operating_profit'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['other'], $r['other'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['net_profit'], $r['net_profit'], 0.001, $c['why']);
            $this->assertEquals($c['net_margin'], $r['net_margin'], $c['why']);
        }
    }

    public function test_commissions_and_outsourced_lab_are_above_gross_profit(): void
    {
        $r = StatementMath::income($this->sheet()['income'][0]['rows']);
        $this->assertSame(['5000', '5020', '5100'], array_column($r['cost']['lines'], 'code'));
        $this->assertNotContains('5100', array_column($r['opex']['lines'], 'code'));
    }

    public function test_an_account_the_sheet_does_not_know_still_lands_somewhere_sensible(): void
    {
        $r = StatementMath::income([['code' => '4999', 'type' => 'income', 'net' => -50], ['code' => '5999', 'type' => 'expense', 'net' => 20]]);
        $this->assertEqualsWithDelta(50, $r['revenue']['total'], 0.001);
        $this->assertEqualsWithDelta(20, $r['opex']['total'], 0.001);
    }

    public function test_balance_sheet_matches_the_sheet(): void
    {
        foreach ($this->sheet()['balance'] as $c) {
            $r = StatementMath::balanceSheet($c['rows'], $c['current_profit'], $c['prior_profit']);
            foreach (['current_assets' => 'current_assets', 'fixed_assets' => 'fixed_assets'] as $k => $_) {
                $this->assertEqualsWithDelta($c[$k], $r[$k]['total'], 0.001, $c['why']." / $k");
            }
            foreach (['current_liabilities', 'long_term_liabilities'] as $k) {
                $this->assertEqualsWithDelta($c[$k], $r[$k]['total'], 0.001, $c['why']." / $k");
            }
            foreach (['assets', 'liabilities', 'equity_total', 'liabilities_and_equity', 'difference'] as $k) {
                $this->assertEqualsWithDelta($c[$k], $r[$k], 0.001, $c['why']." / $k");
            }
            $this->assertSame($c['balanced'], $r['balanced'], $c['why']);
            $retained = collect($r['equity']['lines'])->firstWhere('code', '3900')['amount'] ?? 0;
            $this->assertEqualsWithDelta($c['retained'], $retained, 0.001, $c['why']);
        }
    }

    public function test_cash_flow_matches_the_sheet_and_ties_to_the_cash_and_bank(): void
    {
        foreach ($this->sheet()['cash_flow'] as $c) {
            $r = StatementMath::cashFlow($c['open'], $c['close'], $c['profit']);
            $this->assertEqualsWithDelta($c['operating'], $r['operating']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['investing'], $r['investing']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['financing'], $r['financing']['total'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['net_change'], $r['net_change'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['opening_cash'], $r['opening_cash'], 0.001, $c['why']);
            $this->assertEqualsWithDelta($c['closing_cash'], $r['closing_cash'], 0.001, $c['why']);
            $this->assertSame($c['reconciles'], $r['reconciles'], $c['why']);
        }
    }

    public function test_the_equipment_lines_of_the_cash_flow_follow_the_sheet_and_the_totals_never_change(): void
    {
        $sheet = json_decode(file_get_contents(__DIR__.'/../Fixtures/cashflow_assets_cases.json'), true);

        foreach ($sheet['cases'] as $c) {
            $new = StatementMath::cashFlow($c['open'], $c['close'], $c['profit'], $c['assets']);
            $old = StatementMath::cashFlow($c['open'], $c['close'], $c['profit']);

            $this->assertEqualsWithDelta($c['operating'], $new['operating']['total'], 0.001, $c['name'].' — operating');
            $this->assertEqualsWithDelta($c['investing'], $new['investing']['total'], 0.001, $c['name'].' — investing');
            $this->assertEqualsWithDelta($c['financing'], $new['financing']['total'], 0.001, $c['name'].' — financing');
            $this->assertEqualsWithDelta($c['net_change'], $new['net_change'], 0.001, $c['name'].' — net change');
            $this->assertTrue($new['reconciles'], $c['name'].' — ties to the cash and bank');

            // the same whole, with or without the equipment presentation
            $this->assertEqualsWithDelta($old['net_change'], $new['net_change'], 0.001, $c['name'].' — net change is unchanged');
            $this->assertEqualsWithDelta($old['operating']['total'] + $old['investing']['total'], $new['operating']['total'] + $new['investing']['total'], 0.001, $c['name'].' — operating plus investing is unchanged');

            $got = [];
            foreach (array_merge($new['operating']['lines'], $new['investing']['lines']) as $l) {
                if (in_array($l['key'], ['depreciation', 'gain_on_disposal', 'loss_on_disposal', 'equipment_sold', 'equipment_bought'], true)) {
                    $got[$l['key']] = $l['amount'];
                }
            }
            $this->assertEquals($c['lines'], $got, $c['name'].' — the equipment lines');
        }
    }

    public function test_a_cash_flow_that_does_not_tie_is_shown_not_hidden(): void
    {
        $r = StatementMath::cashFlow(['1000' => 0, '3000' => 0], ['1000' => 500, '3000' => 0], 100);
        $this->assertFalse($r['reconciles']);
        $this->assertEqualsWithDelta(400, $r['difference'], 0.001);
    }
}
