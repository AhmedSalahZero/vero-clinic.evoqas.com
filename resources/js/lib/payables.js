// The sums shown while an expense or a supplier bill is typed. They mirror the server (app/Support/PayablesMath.php);
// the server is the one that decides, this only previews.
// VAT and the tax we withhold are both worked on the amount before VAT. The supplier is owed: amount + VAT − withheld.

const num = (v) => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0 ? n : 0;
};
const r2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

export function billTotals(lines = [], { vatOn = false, vatRate = 0, whtOn = false, whtRate = 0 } = {}) {
    const net = r2(lines.reduce((a, l) => a + r2(num(l.amount)), 0));
    const vat = vatOn ? r2((net * num(vatRate)) / 100) : 0;
    const wht = whtOn ? r2((net * num(whtRate)) / 100) : 0;
    return { net, vat, wht, payable: r2(net + vat - wht) };
}

export function expenseTotals(net, { vatOn = false, vatRate = 0 } = {}) {
    const n = r2(num(net));
    const vat = vatOn ? r2((n * num(vatRate)) / 100) : 0;
    return { net: n, vat, total: r2(n + vat) };
}

// The drawers an expense in cash may have come from: the open ones, and the closed ones where at least half of it is missing.
export function drawerChoices(drawers = [], branch, total) {
    return drawers.filter((d) => (!branch || d.branch_id === branch) && (d.open || (total > 0 && d.left * 2 >= total)));
}

// What is sent for a bill: lines without an amount are left out.
export function billPayload(f) {
    return {
        ...f,
        lines: f.lines.filter((l) => num(l.amount) > 0).map((l) => ({ category_id: l.category_id, description: String(l.description || '').trim(), amount: num(l.amount) })),
    };
}
