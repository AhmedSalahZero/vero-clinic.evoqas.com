<?php

namespace App\Support;

/**
 * The arithmetic of the three financial statements, with no database in it so it can be checked against a hand-worked sheet.
 * Every input is the debit-minus-credit total ("net") of an account; the statement turns it into the amount a reader expects.
 */
final class StatementMath
{
    public const REVENUE_EXCLUDED = ['4090', '4100', '4110'];   // discounts are taken off revenue; exchange gains are "other"
    public const DISCOUNTS        = ['4090'];
    public const OTHER_INCOME     = ['4100', '4110'];
    public const COST_OF_SERVICES = ['5000', '5010', '5020', '5100'];   // D-8: commissions and outsourced lab/imaging sit above gross profit
    public const OTHER_EXPENSE    = ['5930', '5940', '5370'];
    public const FIXED_ASSETS     = ['1300', '1310', '1390'];
    public const LONG_TERM        = ['2500'];
    public const CASH             = ['1000', '1010'];

    private static function r(float $v): float
    {
        $v = round($v, 2);

        return $v == 0.0 ? 0.0 : $v;
    }

    private static function pct(float $part, float $whole): ?float
    {
        return abs($whole) < 0.005 ? null : round($part / $whole * 100, 1);
    }

    /** @param list<array{code:string,amount:float}> $lines */
    private static function sum(array $lines): float
    {
        return self::r(array_sum(array_column($lines, 'amount')));
    }

    /** Lines of one section: smallest codes first, zero lines left out. */
    private static function keep(array $lines): array
    {
        $lines = array_values(array_filter($lines, fn ($l) => abs($l['amount']) >= 0.005));
        usort($lines, fn ($a, $b) => strcmp((string) ($a['code'] ?? ''), (string) ($b['code'] ?? '')));

        return $lines;
    }

    /** @param list<array{code:string,type:string,net:float}> $rows the income and expense accounts for the period */
    public static function income(array $rows): array
    {
        $revenue = $discounts = $otherIn = $cost = $opex = $otherOut = [];

        foreach ($rows as $a) {
            $code = (string) $a['code'];
            $net  = (float) $a['net'];

            if ($a['type'] === 'income') {
                if (in_array($code, self::DISCOUNTS, true)) {
                    $discounts[] = ['code' => $code, 'amount' => self::r($net)];
                } elseif (in_array($code, self::OTHER_INCOME, true)) {
                    $otherIn[] = ['code' => $code, 'amount' => self::r(-$net)];
                } else {
                    $revenue[] = ['code' => $code, 'amount' => self::r(-$net)];
                }
            } elseif ($a['type'] === 'expense') {
                $line = ['code' => $code, 'amount' => self::r($net)];
                if (in_array($code, self::COST_OF_SERVICES, true)) {
                    $cost[] = $line;
                } elseif (in_array($code, self::OTHER_EXPENSE, true)) {
                    $otherOut[] = $line;
                } else {
                    $opex[] = $line;
                }
            }
        }

        [$revenue, $discounts, $otherIn, $cost, $opex, $otherOut] = array_map([self::class, 'keep'], [$revenue, $discounts, $otherIn, $cost, $opex, $otherOut]);

        $rev      = self::sum($revenue);
        $disc     = self::sum($discounts);
        $netRev   = self::r($rev - $disc);
        $costT    = self::sum($cost);
        $gross    = self::r($netRev - $costT);
        $opexT    = self::sum($opex);
        $operating = self::r($gross - $opexT);
        $other    = self::r(self::sum($otherIn) - self::sum($otherOut));
        $net      = self::r($operating + $other);

        return [
            'revenue' => ['lines' => $revenue, 'total' => $rev], 'discounts' => ['lines' => $discounts, 'total' => $disc], 'net_revenue' => $netRev,
            'cost' => ['lines' => $cost, 'total' => $costT], 'gross_profit' => $gross, 'gross_margin' => self::pct($gross, $netRev),
            'opex' => ['lines' => $opex, 'total' => $opexT], 'operating_profit' => $operating,
            'other_income' => ['lines' => $otherIn, 'total' => self::sum($otherIn)], 'other_expense' => ['lines' => $otherOut, 'total' => self::sum($otherOut)], 'other' => $other,
            'net_profit' => $net, 'net_margin' => self::pct($net, $netRev),
        ];
    }

    /**
     * @param list<array{code:string,type:string,net:float}> $rows       balance-sheet accounts on the date
     * @param float $currentProfit profit of the year so far; $priorProfit profit of earlier years not yet moved to retained earnings
     */
    public static function balanceSheet(array $rows, float $currentProfit, float $priorProfit): array
    {
        $current = $fixed = $cLiab = $lLiab = $equity = [];
        $retained = self::r($priorProfit);

        foreach ($rows as $a) {
            $code = (string) $a['code'];
            $net  = (float) $a['net'];

            if ($a['type'] === 'asset') {
                $line = ['code' => $code, 'amount' => self::r($net)];
                in_array($code, self::FIXED_ASSETS, true) ? $fixed[] = $line : $current[] = $line;
            } elseif ($a['type'] === 'liability') {
                $line = ['code' => $code, 'amount' => self::r(-$net)];
                in_array($code, self::LONG_TERM, true) ? $lLiab[] = $line : $cLiab[] = $line;
            } elseif ($a['type'] === 'equity') {
                if ($code === '3900') {
                    $retained = self::r($retained - $net);
                } else {
                    $equity[] = ['code' => $code, 'amount' => self::r(-$net)];
                }
            }
        }
        $equity[] = ['code' => '3900', 'amount' => $retained];

        [$current, $fixed, $cLiab, $lLiab, $equity] = array_map([self::class, 'keep'], [$current, $fixed, $cLiab, $lLiab, $equity]);

        $assets   = self::r(self::sum($current) + self::sum($fixed));
        $liab     = self::r(self::sum($cLiab) + self::sum($lLiab));
        $equityT  = self::r(self::sum($equity) + $currentProfit);
        $diff     = self::r($assets - $liab - $equityT);

        return [
            'current_assets' => ['lines' => $current, 'total' => self::sum($current)], 'fixed_assets' => ['lines' => $fixed, 'total' => self::sum($fixed)], 'assets' => $assets,
            'current_liabilities' => ['lines' => $cLiab, 'total' => self::sum($cLiab)], 'long_term_liabilities' => ['lines' => $lLiab, 'total' => self::sum($lLiab)], 'liabilities' => $liab,
            'equity' => ['lines' => $equity, 'total' => self::sum($equity)], 'current_profit' => self::r($currentProfit), 'equity_total' => $equityT,
            'liabilities_and_equity' => self::r($liab + $equityT), 'difference' => $diff, 'balanced' => abs($diff) < 0.005,
        ];
    }

    /**
     * @param array<string,float> $open  net balance of every account at the start of the period (opening balances included)
     * @param array<string,float> $close net balance of every account at the end
     */
    /**
     * The cash flow, by the indirect method, from the movement of every balance-sheet account.
     *
     * $assets (optional; an empty array means "no equipment activity") makes the equipment lines read the way an accountant expects after assets have been depreciated and sold:
     * depreciation expense of the period added back, the gain or loss on a sale taken out of the profit (it is not cash), the money from selling
     * equipment under investing, and what is left of the movement as equipment bought. The totals are the same with or without it.
     *
     * @param  array{depreciation?: float, gain?: float, loss?: float, proceeds?: float}|null  $assets
     */
    public static function cashFlow(array $open, array $close, float $profit, ?array $assets = null): array
    {
        $codes = array_unique(array_merge(array_keys($open), array_keys($close)));
        sort($codes, SORT_STRING);
        $delta = fn (string $c) => (float) ($close[$c] ?? 0) - (float) ($open[$c] ?? 0);

        $operating = [['key' => 'profit', 'code' => null, 'amount' => self::r($profit)]];
        $investing = $financing = [];
        $depLine   = 0.0;                          // minus the movement of accumulated depreciation
        $equipment = 0.0;                          // minus the movement of the cost of equipment

        foreach ($codes as $c) {
            $c = (string) $c;
            $d = $delta($c);
            if (in_array($c, self::CASH, true) || abs($d) < 0.005) {
                continue;
            }
            $first = $c[0];

            if ($c === '1390') {
                $depLine += -$d;
                $assets !== null || $operating[] = ['key' => 'depreciation', 'code' => $c, 'amount' => self::r(-$d)];
            } elseif (in_array($c, ['1300', '1310'], true)) {
                $equipment += -$d;
                $assets !== null || $investing[] = ['key' => 'account', 'code' => $c, 'amount' => self::r(-$d)];
            } elseif ($first === '1' || ($first === '2' && ! in_array($c, self::LONG_TERM, true))) {
                $operating[] = ['key' => 'account', 'code' => $c, 'amount' => self::r(-$d)];
            } elseif (in_array($c, self::LONG_TERM, true) || ($first === '3' && $c !== '3900')) {
                $financing[] = ['key' => 'account', 'code' => $c, 'amount' => self::r(-$d)];
            }
        }

        if ($assets !== null) {
            $dep   = self::r((float) ($assets['depreciation'] ?? 0));
            $gain  = self::r((float) ($assets['gain'] ?? 0));
            $loss  = self::r((float) ($assets['loss'] ?? 0));
            $sold  = self::r((float) ($assets['proceeds'] ?? 0));

            // operating: the wear of the period is added back; a gain or loss on a sale is not cash, so it comes out of the profit
            $dep !== 0.0  && $operating[] = ['key' => 'depreciation', 'code' => '5400', 'amount' => $dep];
            $gain !== 0.0 && $operating[] = ['key' => 'gain_on_disposal', 'code' => '4110', 'amount' => -$gain];
            $loss !== 0.0 && $operating[] = ['key' => 'loss_on_disposal', 'code' => '5940', 'amount' => $loss];

            // investing: whatever the balances say about equipment and its wear, less what was already shown above
            $net = self::r($equipment + $depLine - $dep + $gain - $loss);
            $sold !== 0.0 && $investing[] = ['key' => 'equipment_sold', 'code' => null, 'amount' => $sold];
            self::r($net - $sold) !== 0.0 && $investing[] = ['key' => 'equipment_bought', 'code' => '1300', 'amount' => self::r($net - $sold)];
        }

        $op = self::sum($operating);
        $in = self::sum($investing);
        $fi = self::sum($financing);
        $net = self::r($op + $in + $fi);

        $cashOpen  = self::r(array_sum(array_map(fn ($c) => (float) ($open[$c] ?? 0), self::CASH)));
        $cashClose = self::r(array_sum(array_map(fn ($c) => (float) ($close[$c] ?? 0), self::CASH)));
        $diff      = self::r($cashClose - $cashOpen - $net);

        return [
            'operating' => ['lines' => $operating, 'total' => $op], 'investing' => ['lines' => $investing, 'total' => $in], 'financing' => ['lines' => $financing, 'total' => $fi],
            'net_change' => $net, 'opening_cash' => $cashOpen, 'closing_cash' => $cashClose, 'difference' => $diff, 'reconciles' => abs($diff) < 0.005,
        ];
    }

    /** Puts last year's figure beside this year's on every line (a line only one year has shows 0 in the other). */
    public static function align(array $section, ?array $prior): array
    {
        if ($prior === null) {
            return $section;
        }

        $by = [];
        foreach ($prior['lines'] as $l) {
            $by[(string) $l['code']] = (float) $l['amount'];
        }
        $lines = [];
        foreach ($section['lines'] as $l) {
            $l['prior'] = $by[(string) $l['code']] ?? 0.0;
            unset($by[(string) $l['code']]);
            $lines[] = $l;
        }
        foreach ($by as $code => $amount) {
            $lines[] = ['code' => (string) $code, 'amount' => 0.0, 'prior' => $amount];
        }
        usort($lines, fn ($a, $b) => strcmp((string) $a['code'], (string) $b['code']));

        return ['lines' => $lines, 'prior_total' => (float) $prior['total']] + $section;
    }
}
