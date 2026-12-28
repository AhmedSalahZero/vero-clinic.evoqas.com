// Vero Clinics — the rows of the three statements, and the quick period choices.
// Pure functions: they take the pack the server sends and turn it into rows to show, so they can be tested without a screen.

const pad = (n) => String(n).padStart(2, '0');
const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** From and to for a quick choice, counted from "today" (a yyyy-mm-dd text). */
// the lines of the cash flow that are not an account, and the wording of each
const CASH_LABEL = { profit: 'st_cf_profit', depreciation: 'st_cf_dep', gain_on_disposal: 'st_cf_gain', loss_on_disposal: 'st_cf_loss', equipment_sold: 'st_cf_sold', equipment_bought: 'st_cf_bought' };

export function periodRange(kind, today) {
    const [y, m, d] = today.split('-').map(Number);
    const day = new Date(y, m - 1, d);
    const first = (yy, mm) => new Date(yy, mm, 1);
    const last = (yy, mm) => new Date(yy, mm + 1, 0);
    switch (kind) {
        case 'month': return { from: iso(first(y, m - 1)), to: today };
        case 'last_month': return { from: iso(first(y, m - 2)), to: iso(last(y, m - 2)) };
        case 'quarter': { const q = Math.floor((m - 1) / 3) * 3; return { from: iso(first(y, q)), to: today }; }
        case 'year': return { from: iso(first(y, 0)), to: today };
        case 'last_year': return { from: iso(first(y - 1, 0)), to: iso(last(y - 1, 11)) };
        default: return { from: iso(day), to: iso(day) };
    }
}

const sign = (v) => (v === undefined || v === null ? null : v);

/** Rows of profit & loss: { k: head|line|sub|total|pct, label, amount, prior, code } */
export function incomeRows(pack, t, nm) {
    const c = pack.income.current;
    const p = pack.income.prior;
    const cmp = pack.compare && !!p;
    const rows = [];
    const head = (label) => rows.push({ k: 'head', label });
    const lines = (sec) => sec.lines.forEach((l) => rows.push({ k: 'line', label: nm(l), amount: l.amount, prior: cmp ? l.prior ?? 0 : null, code: l.code }));
    const line = (k, label, amount, prior) => rows.push({ k, label, amount, prior: cmp ? sign(prior) : null });
    const pct = (label, v, pv) => { if (v !== null) rows.push({ k: 'pct', label, amount: v, prior: cmp && pv !== null && pv !== undefined ? pv : null }); };

    head(t('st_revenue')); lines(c.revenue); line('sub', t('st_revenue'), c.revenue.total, p?.revenue.total);
    if (c.discounts.lines.length || (cmp && p.discounts.total)) { head(t('st_discounts')); lines(c.discounts); line('sub', t('st_discounts'), -c.discounts.total, p ? -p.discounts.total : null); }
    line('total', t('st_net_revenue'), c.net_revenue, p?.net_revenue);
    if (c.cost.lines.length || (cmp && p.cost.total)) { head(t('st_cost')); lines(c.cost); line('sub', t('st_cost'), -c.cost.total, p ? -p.cost.total : null); }
    line('total', t('st_gross'), c.gross_profit, p?.gross_profit);
    pct(t('st_margin_gross'), c.gross_margin, p?.gross_margin);
    head(t('st_opex')); lines(c.opex); line('sub', t('st_opex'), -c.opex.total, p ? -p.opex.total : null);
    line('total', t('st_operating'), c.operating_profit, p?.operating_profit);
    if (c.other_income.lines.length || c.other_expense.lines.length || (cmp && p.other)) {
        head(t('st_other')); lines(c.other_income); lines(c.other_expense); line('sub', t('st_other'), c.other, p?.other);
    }
    line('total', t('st_net_profit'), c.net_profit, p?.net_profit);
    pct(t('st_margin_net'), c.net_margin, p?.net_margin);

    return rows;
}

/** Rows of "what we own and owe". */
export function balanceRows(pack, t, nm) {
    const c = pack.balance.current;
    const p = pack.balance.prior;
    const cmp = pack.compare && !!p;
    const rows = [];
    const head = (label) => rows.push({ k: 'head', label });
    const lines = (sec) => sec.lines.forEach((l) => rows.push({ k: 'line', label: nm(l), amount: l.amount, prior: cmp ? l.prior ?? 0 : null, code: l.code }));
    const line = (k, label, amount, prior) => rows.push({ k, label, amount, prior: cmp ? sign(prior) : null });

    head(t('st_current_assets')); lines(c.current_assets);
    if (c.fixed_assets.lines.length || (cmp && p.fixed_assets.total)) { head(t('st_fixed_assets')); lines(c.fixed_assets); }
    line('total', t('st_total_assets'), c.assets, p?.assets);
    head(t('st_current_liab')); lines(c.current_liabilities);
    if (c.long_term_liabilities.lines.length || (cmp && p.long_term_liabilities.total)) { head(t('st_long_liab')); lines(c.long_term_liabilities); }
    line('total', t('st_total_liab'), c.liabilities, p?.liabilities);
    head(t('st_equity')); lines(c.equity);
    line('line', t('st_current_profit'), c.current_profit, p?.current_profit);
    line('total', t('st_total_equity'), c.equity_total, p?.equity_total);
    line('total', t('st_total_le'), c.liabilities_and_equity, p?.liabilities_and_equity);

    return rows;
}

/** Rows of cash flow (no last-year column). */
export function cashRows(pack, t, nm) {
    const c = pack.cash;
    const rows = [];
    const block = (label, sec) => {
        rows.push({ k: 'head', label });
        sec.lines.forEach((l) => rows.push({ k: 'line', label: CASH_LABEL[l.key] ? t(CASH_LABEL[l.key]) : nm(l), amount: l.amount, code: l.code }));
        rows.push({ k: 'sub', label, amount: sec.total });
    };
    block(t('st_op'), c.operating); block(t('st_inv'), c.investing); block(t('st_fin'), c.financing);
    rows.push({ k: 'total', label: t('st_net_change'), amount: c.net_change });
    rows.push({ k: 'line', label: t('st_open_cash'), amount: c.opening_cash });
    rows.push({ k: 'total', label: t('st_close_cash'), amount: c.closing_cash });

    return rows;
}
