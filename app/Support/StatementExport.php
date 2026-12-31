<?php

namespace App\Support;

/** The issued statements as an Excel workbook: a cover sheet and one sheet for each statement. */
final class StatementExport
{
    /**
     * @param array $d    the pack (StatementService::pack)
     * @param array $meta company, number, prepared_by, issued_on, is_draft
     */
    public static function workbook(array $d, array $meta, string $locale): string
    {
        $t   = fn (string $k, array $r = []) => trans('ui.'.$k, $r, $locale);
        $ar  = $locale === 'ar';
        $nm  = fn (array $x) => $ar && ! empty($x['name_ar']) ? $x['name_ar'] : ($x['name'] ?? ($x['code'] ?? ''));
        $cmp = (bool) $d['compare'];
        $cur = $d['currency'];

        $branch = $d['branch'] ? $nm($d['branch']) : $t('st_all_branches');
        $cover = [
            [[$meta['company'], 't']], [[$t('st_cover'), 'b']], [],
            [$t('st_period'), $d['period']['from'].'  →  '.$d['period']['to']],
            [$t('st_branch'), $branch],
            [$t('st_number'), $meta['number']],
            [$t('st_prepared_by'), $meta['prepared_by']],
            [$t('st_issued_on'), $meta['issued_on']],
            [$t('st_currency'), $cur],
            [$t('st_status'), $meta['is_draft'] ? $t('st_draft') : $t('st_final')],
            [], [[$t('st_basis_title'), 'b']], [$t('st_basis_text', ['currency' => $cur])], [$t('st_branch_note')],
        ];
        if ($meta['is_draft']) {
            array_splice($cover, 2, 0, [[[$t('st_draft').' — '.$t('st_draft_note'), 'b']]]);
        }

        $head = fn (string $title, array $cols) => [[[$title, 't']], [], array_map(fn ($c) => [$c, 'h'], $cols)];
        $row  = function (array $l, bool $withPrior) use ($nm) {
            $r = [$nm($l), [(float) $l['amount'], 'n']];

            return $withPrior ? array_merge($r, [[(float) ($l['prior'] ?? 0), 'n']]) : $r;
        };
        $block = function (string $label, array $section, bool $withPrior) use ($row) {
            $out = [[[$label, 'b']]];
            foreach ($section['lines'] as $l) {
                $out[] = $row($l, $withPrior);
            }

            return $out;
        };
        $total = fn (string $label, $v, $p, bool $withPrior) => $withPrior ? [[$label, 'b'], [(float) $v, 'bn'], [(float) ($p ?? 0), 'bn']] : [[$label, 'b'], [(float) $v, 'bn']];

        // Profit & loss
        $i = $d['income']['current'];
        $ip = $d['income']['prior'];
        $cols = $cmp ? [$t('st_col_item'), $t('st_col_amount'), $t('st_col_last_year')] : [$t('st_col_item'), $t('st_col_amount')];
        $pl = $head($t('st_tab_pl').' — '.$d['period']['from'].' → '.$d['period']['to'], $cols);
        $pl = array_merge($pl, $block($t('st_revenue'), $i['revenue'], $cmp), [$total($t('st_revenue'), $i['revenue']['total'], $ip['revenue']['total'] ?? 0, $cmp)]);
        if ($i['discounts']['lines']) {
            $pl = array_merge($pl, $block($t('st_discounts'), $i['discounts'], $cmp), [$total($t('st_discounts'), -$i['discounts']['total'], -($ip['discounts']['total'] ?? 0), $cmp)]);
        }
        $pl[] = $total($t('st_net_revenue'), $i['net_revenue'], $ip['net_revenue'] ?? 0, $cmp);
        $pl = array_merge($pl, $block($t('st_cost'), $i['cost'], $cmp), [$total($t('st_cost'), -$i['cost']['total'], -($ip['cost']['total'] ?? 0), $cmp)]);
        $pl[] = $total($t('st_gross'), $i['gross_profit'], $ip['gross_profit'] ?? 0, $cmp);
        $pl = array_merge($pl, $block($t('st_opex'), $i['opex'], $cmp), [$total($t('st_opex'), -$i['opex']['total'], -($ip['opex']['total'] ?? 0), $cmp)]);
        $pl[] = $total($t('st_operating'), $i['operating_profit'], $ip['operating_profit'] ?? 0, $cmp);
        if ($i['other_income']['lines'] || $i['other_expense']['lines']) {
            $pl = array_merge($pl, $block($t('st_other_income'), $i['other_income'], $cmp), $block($t('st_other_expense'), $i['other_expense'], $cmp), [$total($t('st_other'), $i['other'], $ip['other'] ?? 0, $cmp)]);
        }
        $pl[] = $total($t('st_net_profit'), $i['net_profit'], $ip['net_profit'] ?? 0, $cmp);

        if ($d['branch']) {
            array_push($pl, [], [$t('st_no_branch_note')]);
        }

        // What we own and owe
        $b  = $d['balance']['current'];
        $bp = $d['balance']['prior'];
        $cols = $cmp ? [$t('st_col_item'), $t('st_col_amount'), $t('st_col_prev_year_end')] : [$t('st_col_item'), $t('st_col_amount')];
        $bs = $head($t('st_tab_bs').' — '.$b['as_of'], $cols);
        $bs = array_merge($bs, $block($t('st_current_assets'), $b['current_assets'], $cmp), $block($t('st_fixed_assets'), $b['fixed_assets'], $cmp), [$total($t('st_total_assets'), $b['assets'], $bp['assets'] ?? 0, $cmp)]);
        $bs = array_merge($bs, $block($t('st_current_liab'), $b['current_liabilities'], $cmp), $block($t('st_long_liab'), $b['long_term_liabilities'], $cmp), [$total($t('st_total_liab'), $b['liabilities'], $bp['liabilities'] ?? 0, $cmp)]);
        $bs = array_merge($bs, $block($t('st_equity'), $b['equity'], $cmp));
        $bs[] = $cmp ? [$t('st_current_profit'), [(float) $b['current_profit'], 'n'], [(float) ($bp['current_profit'] ?? 0), 'n']] : [$t('st_current_profit'), [(float) $b['current_profit'], 'n']];
        $bs[] = $total($t('st_total_equity'), $b['equity_total'], $bp['equity_total'] ?? 0, $cmp);
        $bs[] = $total($t('st_total_le'), $b['liabilities_and_equity'], $bp['liabilities_and_equity'] ?? 0, $cmp);

        // Cash flow
        $c  = $d['cash'];
        $cf = $head($t('st_tab_cf').' — '.$d['period']['from'].' → '.$d['period']['to'], [$t('st_col_item'), $t('st_col_amount')]);
        $cfBlock = function (string $label, array $s) use ($nm, $t) {
            $out = [[[$label, 'b']]];
            foreach ($s['lines'] as $l) {
                $name = match ($l['key']) { 'profit' => $t('st_cf_profit'), 'depreciation' => $t('st_cf_dep'), 'gain_on_disposal' => $t('st_cf_gain'), 'loss_on_disposal' => $t('st_cf_loss'), 'equipment_sold' => $t('st_cf_sold'), 'equipment_bought' => $t('st_cf_bought'), default => $nm($l) };
                $out[] = [$name, [(float) $l['amount'], 'n']];
            }
            $out[] = [[$label, 'b'], [(float) $s['total'], 'bn']];

            return $out;
        };
        $cf = array_merge($cf, $cfBlock($t('st_op'), $c['operating']), $cfBlock($t('st_inv'), $c['investing']), $cfBlock($t('st_fin'), $c['financing']));
        $cf[] = [[$t('st_net_change'), 'b'], [(float) $c['net_change'], 'bn']];
        $cf[] = [$t('st_open_cash'), [(float) $c['opening_cash'], 'n']];
        $cf[] = [[$t('st_close_cash'), 'b'], [(float) $c['closing_cash'], 'bn']];

        $w = $cmp ? [46, 18, 18] : [46, 18];

        return XlsxWriter::build([
            ['name' => $t('st_cover'), 'rows' => $cover, 'widths' => [28, 50], 'rtl' => $ar],
            ['name' => $t('st_tab_pl'), 'rows' => $pl, 'widths' => $w, 'rtl' => $ar],
            ['name' => $t('st_tab_bs'), 'rows' => $bs, 'widths' => $w, 'rtl' => $ar],
            ['name' => $t('st_tab_cf'), 'rows' => $cf, 'widths' => [46, 18], 'rtl' => $ar],
        ]);
    }
}
