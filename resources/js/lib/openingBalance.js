// The "picture on day one" shown while the person fills in the opening balances.
// It mirrors the server's own sum (app/Support/OpeningMath.php): the server is the one that decides, this only previews.
// The owner's share is never typed — it is what the clinic has minus what it owes (the credit held for patients who paid ahead).

const num = (v) => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0 ? n : 0;
};
const r2 = (n) => Math.round((n + Number.EPSILON) * 100) / 100;

export function summarize({ cash = [], bank = 0, stock = 0, equipment = [], owing = [], advances = [], insurers = [], suppliers = [] } = {}) {
    const cashTotal = r2(cash.reduce((a, c) => a + num(c.amount), 0));
    const bankTotal = r2(num(bank));
    const stockTotal = r2(num(stock));
    const equipmentNet = r2(equipment.reduce((a, e) => a + Math.max(0, num(e.cost) - num(e.accumulated)), 0));
    const owingTotal = r2(owing.reduce((a, c) => a + num(c.amount), 0));
    const advancesTotal = r2(advances.reduce((a, c) => a + num(c.amount), 0));
    const insurersTotal = r2(insurers.reduce((a, c) => a + num(c.amount), 0));
    const suppliersTotal = r2(suppliers.reduce((a, c) => a + num(c.amount), 0));
    const assets = r2(cashTotal + bankTotal + stockTotal + equipmentNet + owingTotal + insurersTotal);
    const liabilities = r2(advancesTotal + suppliersTotal);
    return { cash: cashTotal, bank: bankTotal, stock: stockTotal, equipment: equipmentNet, owing: owingTotal, advances: advancesTotal, insurers: insurersTotal, suppliers: suppliersTotal, assets, liabilities, equity: r2(assets - liabilities) };
}

// Same rule the server enforces: you cannot have written off more than the thing cost.
export function overWrittenOff(row) {
    return num(row.accumulated) > num(row.cost) + 0.004;
}

// What is typed goes to the server as it is typed, also when it is wrong: the server answers under the field.
const typed = (v) => v !== '' && v !== null && v !== undefined;
const sent = (v, empty = null) => (typed(v) ? Number(v) : empty);
const LISTS = ['equipment', 'owing', 'advances', 'insurers', 'suppliers'];
const inUse = (list, r) => (list === 'equipment' ? String(r.name || '').trim() !== '' || typed(r.cost) || typed(r.accumulated) : Boolean(r.patient || r.id) || typed(r.amount));

// The page drops its empty rows before saving, so the row the server names is the row on the screen.
export const usedRows = (form) => Object.fromEntries(LISTS.map((k) => [k, (form[k] ?? []).filter((r) => inUse(k, r))]));
export const usedCash = (cash = []) => cash.filter((c) => typed(c.amount));

// Something to send, right or wrong.
export function hasAnything(form) {
    return [form.bank, form.stock, ...(form.cash ?? []).map((c) => c.amount), ...LISTS.flatMap((k) => (form[k] ?? []).map((r) => r.amount ?? r.cost))].some((v) => typed(v) && Number(v) !== 0);
}

export function payload(asOf, form) {
    const { equipment, owing, advances, insurers, suppliers } = usedRows(form);
    return {
        as_of: asOf,
        cash: usedCash(form.cash).map((c) => ({ branch_id: c.branch_id, amount: sent(c.amount) })),
        bank: sent(form.bank, 0),
        stock: sent(form.stock, 0),
        equipment: equipment.map((e) => ({ name: String(e.name || '').trim(), group: e.group, cost: sent(e.cost), accumulated: sent(e.accumulated, 0) })),
        owing: owing.map((r) => ({ patient_id: r.patient?.id ?? null, amount: sent(r.amount) })),
        advances: advances.map((r) => ({ patient_id: r.patient?.id ?? null, amount: sent(r.amount) })),
        insurers: insurers.map((r) => ({ insurer_id: r.id ? Number(r.id) : null, amount: sent(r.amount) })),
        suppliers: suppliers.map((r) => ({ supplier_id: r.id ? Number(r.id) : null, amount: sent(r.amount) })),
    };
}
