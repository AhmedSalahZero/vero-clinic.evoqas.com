// Invoices, the drawer, payments, credit notes, packages.
import { R, TAG, TODAY, last, mine, one, reason, send, sql } from './saves-core.mjs';

export default async function () {
    const cash = (id) => ({ method: 'cash', amount: 100 });
    await R('POST cashier/shifts', { by: 'cashier', body: () => ({ opening_float: 0 }), count: ['cashier_shifts'], bad: [[{ opening_float: '' }, ['opening_float']], [{ opening_float: -5 }, ['opening_float']]], vue: 'Pages/Cashier/Index' });

    // ── an invoice from draft to money: consultation 450 + laser 1,500 + 14% VAT 210 = 2,160 ──
    const inv = () => mine('invoices', "number is null or number like 'INV-20%'"), at = () => `/invoices/${inv()}`;
    const lines = { lines: [{ service_id: 1, quantity: 1 }, { service_id: 15, quantity: 1 }], discount_type: 'percent', discount_value: 0, invoice_date: TODAY };
    await R('POST invoices', { by: 'cashier', deny: ['pharmacy', 'doctor'], body: () => ({ patient_id: 1 }), count: ['invoices'], bad: [[{ patient_id: null }, ['patient_id']]], vue: 'Pages/Invoices/Index' });
    await R('PUT invoices/{invoice}', { by: 'cashier', deny: ['pharmacy', 'doctor'], json: true, path: at, body: () => lines, count: ['invoice_lines'], rows: 2, bad: [[{ lines: [{ service_id: 1, quantity: 0 }] }, ['lines']], [{ discount_type: 'x' }, ['discount_type']]] });
    await R('POST invoices/{invoice}/refresh', { by: 'cashier', deny: ['pharmacy', 'doctor'], json: true, many: true, path: () => `/invoices/${one("select min(id) from invoices where status='draft' and visit_id is not null and branch_id=1")}/refresh` });
    // 50% off is above what the desk may give: a manager approves it
    await send('cashier', 'PUT', at(), { ...lines, discount_value: 50, discount_reason: 'Family' }, { json: true });
    await R('POST invoices/{invoice}/approve-discount', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `${at()}/approve-discount`, after: [`select discount_approved_by is not null from invoices where id=${inv() ?? 0}`, 1] });
    await send('cashier', 'PUT', at(), lines, { json: true });
    await R('POST invoices/{invoice}/issue', { by: 'cashier', deny: ['pharmacy', 'doctor'], path: () => `${at()}/issue`, after: [`select concat(status,'/',total) from invoices where id=${inv() ?? 0}`, 'issued/2160.00'] });
    await R('POST invoices/{invoice}/draft', { by: 'accountant', deny: ['pharmacy', 'cashier'], path: () => `${at()}/draft`, after: [`select status from invoices where id=${inv() ?? 0}`, 'draft'] });
    await new Promise((r) => setTimeout(r, 8200));
    await send('cashier', 'POST', `${at()}/issue`);
    const books = one('select count(*) from journal_entries');
    await R('POST invoices/{invoice}/payments', { by: 'cashier', deny: ['pharmacy', 'accountant'], path: () => `${at()}/payments`, body: cash, count: ['payments'], bad: [[{ amount: 999999 }, ['amount']], [{ method: 'gold' }, ['method']]], vue: 'Pages/Invoices/Show',
        then: async () => { const n = Number(one('select count(*) from journal_entries')) - Number(books); if (n !== 1) console.log(`   journal entries added by one payment: ${n}`); } });
    await R('POST payments/{payment}/void', { by: 'cashier', deny: ['pharmacy', 'doctor'], path: () => `/payments/${last('payments')}/void`, body: () => ({ reason: 'Wrong amount' }), after: ['select status from payments order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Invoices/Show' });
    await send('cashier', 'POST', `${at()}/payments`, { method: 'cash', amount: 2160 });
    const line = () => Number(one(`select id from invoice_lines where invoice_id=${inv()} order by id limit 1`));
    // giving the consultation back: 450
    await R('POST invoices/{invoice}/credit-notes', { by: 'owner', deny: ['pharmacy', 'doctor'], path: () => `${at()}/credit-notes`, body: () => ({ lines: [{ invoice_line_id: line(), quantity: 1 }], reason: 'Not seen', settlement: 'credit' }), count: ['credit_notes'], bad: [[{ reason: '' }, ['reason']], [{ lines: [] }, ['lines']], [{ lines: [{ invoice_line_id: line(), quantity: 5 }] }, []]], vue: 'Pages/Invoices/Show' });
    await R('POST patients/{patient}/credit-refunds', { by: 'cashier', deny: ['pharmacy', 'doctor'], path: () => '/patients/1/credit-refunds', body: () => ({ method: 'cash', amount: 50 }), count: ['payments'], bad: [[{ amount: '' }, ['amount']], [{ amount: 90000 }, ['amount']]], vue: 'Pages/Patients/Show' });
    await R('POST patients/{patient}/advances', { by: 'cashier', deny: ['pharmacy', 'doctor'], path: () => '/patients/1/advances', body: () => ({ method: 'cash', amount: 300 }), count: ['payments'], bad: [[{ amount: 0 }, ['amount']]], vue: 'Pages/Patients/Show' });
    await send('owner', 'POST', '/invoices', { patient_id: 1 });
    await R('DELETE invoices/{invoice}', { by: 'owner', deny: ['pharmacy', 'doctor'], path: at, count: ['invoices'], rows: -1 });
    await new Promise((r) => setTimeout(r, 8200));
    await send('cashier', 'POST', '/invoices', { patient_id: 1 });
    await send('cashier', 'PUT', at(), { ...lines, lines: [{ service_id: 5, quantity: 1 }] }, { json: true });
    await send('cashier', 'POST', `${at()}/issue`);
    await R('POST invoices/{invoice}/cancel', { by: 'accountant', deny: ['pharmacy', 'cashier'], path: () => `${at()}/cancel`, body: () => ({ reason: 'By mistake' }), after: [`select status from invoices where id=${inv() ?? 0}`, 'cancelled'], bad: reason, vue: 'Pages/Invoices/Show' });

    // ── packages: 5 lasers for 6,000 + VAT 840 ──
    const sold = () => mine('patient_packages', "number like 'PK-20%' or name like 'Saved%'");
    const pack = { name: `Saved pack ${TAG}`, service_id: 15, sessions: 5, price: 6000, validity_days: 90, is_active: true };
    await R('POST package-templates', { by: 'owner', deny: ['pharmacy', 'cashier'], body: () => pack, count: ['packages'], bad: [[{ name: '', sessions: 0, price: '' }, ['name', 'sessions', 'price']]], vue: 'Pages/Packages/Index' });
    await R('PUT package-templates/{template}', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `/package-templates/${last('packages')}`, body: () => ({ ...pack, price: 6500 }), after: ['select price from packages order by id desc limit 1', '6500.00'], bad: [[{ sessions: 0 }, ['sessions']]], vue: 'Pages/Packages/Index' });
    await R('POST packages/sell', { by: 'cashier', body: () => ({ patient_id: 1, package_id: Number(last('packages')), quantity: 1 }), count: ['invoices'], bad: [[{ patient_id: null, package_id: null }, ['patient_id', 'package_id']]], vue: 'Pages/Packages/Index',
        then: async () => { await new Promise((r) => setTimeout(r, 200)); const i = last('invoices'); await send('cashier', 'POST', `/invoices/${i}/issue`); await send('cashier', 'POST', `/invoices/${i}/payments`, { method: 'card', amount: Number(one(`select total from invoices where id=${i}`)) }); } });
    const p = () => one(`select id from patient_packages where patient_id=1 order by id desc limit 1`);
    await R('POST packages/{patientPackage}/sessions', { by: 'cashier', path: () => `/packages/${p()}/sessions`, body: () => ({ performed_on: TODAY }), count: ['package_sessions'], bad: [[{ performed_on: '2099-01-01' }, ['performed_on']]], vue: 'Pages/Packages/Show' });
    await R('POST package-sessions/{packageSession}/void', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `/package-sessions/${last('package_sessions')}/void`, body: () => ({ reason: 'Not done' }), after: ['select status from package_sessions order by id desc limit 1', 'voided'], bad: reason, vue: 'Pages/Packages/Show' });
    await R('POST packages/{patientPackage}/cancel', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `/packages/${p()}/cancel`, body: () => ({ reason: 'Moved away' }), after: ['select status from patient_packages where patient_id=1 order by id desc limit 1', 'cancelled'], bad: reason, vue: 'Pages/Packages/Show' });
    const old = one("select id from patient_packages where number='PK-HELIO-1'");
    sql(`update patient_packages set expires_on='2026-01-01' where id=${old}`);
    await R('POST packages/{patientPackage}/expire', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `/packages/${old}/expire`, after: [`select status from patient_packages where id=${old}`, 'expired'] });

    const shift = () => one('select id from cashier_shifts where cashier_id=9 order by id desc limit 1');
    await R('POST cashier/shifts/{shift}/close', { by: 'cashier', path: () => `/cashier/shifts/${shift()}/close`, body: () => ({ counted_cash: 1, notes: 'Short on purpose' }), after: [`select status from cashier_shifts where id=${shift() ?? 0}`, 'closed'], bad: [[{ counted_cash: -1 }, ['counted_cash']], [{ counted_cash: null }, []]], vue: 'Pages/Cashier/Index' });
    await R('POST alerts/{alert}/acknowledge', { by: 'owner', deny: ['pharmacy', 'cashier'], path: () => `/alerts/${last('alerts')}/acknowledge`, after: ['select acknowledged_at is not null from alerts order by id desc limit 1', 1] });
}
