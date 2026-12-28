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

export function hasAnything(input) {
    const s = summarize(input);
    return s.assets > 0 || s.liabilities > 0;
}

// What is sent to the server: empty rows are left out, numbers are cleaned.
export function payload(asOf, { cash = [], bank = 0, stock = 0, equipment = [], owing = [], advances = [], insurers = [], suppliers = [] }) {
    return {
        as_of: asOf,
        cash: cash.filter((c) => num(c.amount) > 0).map((c) => ({ branch_id: c.branch_id, amount: num(c.amount) })),
        bank: num(bank),
        stock: num(stock),
        equipment: equipment.filter((e) => String(e.name || '').trim() !== '' || num(e.cost) > 0)
            .map((e) => ({ name: String(e.name || '').trim(), group: e.group, cost: num(e.cost), accumulated: num(e.accumulated) })),
        owing: owing.filter((r) => r.patient && num(r.amount) > 0).map((r) => ({ patient_id: r.patient.id, amount: num(r.amount) })),
        advances: advances.filter((r) => r.patient && num(r.amount) > 0).map((r) => ({ patient_id: r.patient.id, amount: num(r.amount) })),
        insurers: insurers.filter((r) => r.id && num(r.amount) > 0).map((r) => ({ insurer_id: Number(r.id), amount: num(r.amount) })),
        suppliers: suppliers.filter((r) => r.id && num(r.amount) > 0).map((r) => ({ supplier_id: Number(r.id), amount: num(r.amount) })),
    };
}
