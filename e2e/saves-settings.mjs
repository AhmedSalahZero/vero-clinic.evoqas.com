// The clinic's settings, users, services, imports, and what everybody can change for himself.
import { R, TAG, ahead, last, mine, one, sql } from './saves-core.mjs';

export default async function () {
    const by = 'owner', no = ['pharmacy', 'accountant'];
    const org = { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو الطبية', phone: '0225', email: 'info@veroclinics.test' };
    const acc = { vat_rate: 14, wht_sales: 1, wht_purchases: 1, rounding: 'two', fiscal_year_start: 1, posting_mode: 'auto', period_lock: 'monthly', extra_currencies: ['USD'] };
    await R('PATCH settings/organization', { by, deny: no, body: () => org, after: ['select phone from companies where id=1', '0225'], bad: [[{ name: '', email: 'x' }, ['name', 'email']]], vue: 'Pages/Settings/Index' });
    await R('PATCH settings/accounting', { by, deny: no, body: () => acc, bad: [[{ vat_rate: 140 }, ['vat_rate']], [{ wht_sales: 140 }, ['wht_sales']], [{ wht_purchases: '' }, ['wht_purchases']], [{ discount_limit_staff: 140 }, ['discount_limit_staff']], [{ refund_limit_staff: -1 }, ['refund_limit_staff']]], vue: 'Pages/Settings/Index' });
    await R('POST setup/step/{step}', { by, many: true, deny: no, path: () => '/setup/step/3', body: () => acc, after: ['select setup_completed_at is not null from companies where id=1', 1], bad: [[{ vat_rate: 140 }, ['vat_rate']], [{ wht_sales: 140, wht_purchases: 140 }, ['wht_sales', 'wht_purchases']]], vue: 'Pages/Setup/Wizard' });
    const branch = () => last('branches', 'company_id=1');
    await R('POST settings/branches', { by, deny: no, body: () => ({ name: `Saved branch ${TAG}`, code: `S${TAG.slice(-3)}` }), count: ['branches'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Settings/Index' });
    await R('PATCH settings/branches/{branch}', { by, deny: no, path: () => `/settings/branches/${branch()}`, body: () => ({ name: `Saved branch ${TAG}`, code: 'SVD' }), after: ['select code from branches where company_id=1 order by id desc limit 1', 'SVD'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Settings/Index' });
    await R('PATCH settings/branches/{branch}/toggle-active', { by, deny: no, path: () => `/settings/branches/${branch()}/toggle-active`, after: ['select is_active from branches where company_id=1 order by id desc limit 1', 0] });
    // ── services ──
    const service = () => last('services', `name='Saved service ${TAG}'`), sv = { name: `Saved service ${TAG}`, category: 'proc', price: 100, duration_minutes: 20, taxable: false, is_active: true };
    await R('POST services', { by, deny: ['pharmacy', 'reception'], body: () => sv, count: ['services'], bad: [[{ name: '', category: '', price: '', duration_minutes: 1 }, ['name', 'category', 'price', 'duration_minutes']], [{ cost: -1 }, ['cost']]], vue: 'Pages/Services/Form' });
    await R('PATCH services/{service}', { by, deny: ['pharmacy', 'reception'], path: () => `/services/${service()}`, body: () => ({ ...sv, price: 120 }), after: ['select price from services order by id desc limit 1', '120.00'], bad: [[{ price: -1 }, ['price']]], vue: 'Pages/Services/Form' });
    await R('PATCH services/{service}/toggle-active', { by, deny: ['pharmacy', 'reception'], path: () => `/services/${service()}/toggle-active`, after: ['select is_active from services order by id desc limit 1', 0] });
    // ── people ──
    sql('update companies set max_users=60 where id=1');
    const user = () => last('users', `email='saved.${TAG}@nile.test'`), p = process.env.JOURNEY_PASSWORD;
    const week = [...Array(7)].map((_, d) => ({ day: d, on: d < 5, from: '09:00', to: '17:00', break_from: null, break_to: null }));
    const u = { name: 'Dr. Saved', email: `saved.${TAG}@nile.test`, role: 'doctor', branch_id: 1, language: 'en', password: p, password_confirmation: p, doctor: { specialty: 'Skin', color: 'c1', slot_minutes: 20, schedule: week } };
    await R('POST users', { by, deny: no, body: () => u, count: ['users'], bad: [[{ name: '', email: 'x', role: '' }, ['name', 'email', 'role']], [{ email: 'owner@veroclinics.test' }, ['email']], [{ password: '1', password_confirmation: '2' }, ['password']], [{ role: 'super_admin' }, ['role']]], vue: 'Pages/Users/Form' });
    await R('PATCH users/{user}', { by, deny: no, path: () => `/users/${user()}`, body: () => ({ ...u, name: 'Dr. Saved Again' }), after: ['select name from users order by id desc limit 1', 'Dr. Saved Again'], bad: [[{ name: '' }, ['name']]], vue: 'Pages/Users/Form' });
    await R('POST users/{user}/leaves', { by, deny: no, path: () => `/users/${user()}/leaves`, body: () => ({ starts_on: ahead(30), ends_on: ahead(32), reason: 'Course' }), count: ['doctor_leaves'], bad: [[{ starts_on: '' }, ['starts_on']], [{ ends_on: ahead(20) }, ['ends_on']]], vue: 'Pages/Users/Form' });
    await R('DELETE users/{user}/leaves/{leave}', { by, deny: no, path: () => `/users/${user()}/leaves/${last('doctor_leaves')}`, count: ['doctor_leaves'], rows: -1 });
    sql(`update users set invited_at=now(), last_login_at=null where id=${user() ?? 0}`);
    await R('POST users/{user}/resend-invitation', { by, deny: no, path: () => `/users/${user()}/resend-invitation` });
    await R('PATCH users/{user}/toggle-active', { by, deny: no, path: () => `/users/${user()}/toggle-active`, after: ['select is_active from users order by id desc limit 1', 0] });
    // ── from Excel (the screen itself: import.mjs) ──
    const csv = ['file', 'people.csv', Buffer.from(`Name,Gender,Phone\nFrom file ${TAG},M,0155${TAG}1\n`).toString('base64')];
    const token = () => one("select 1") && globalThis.importToken;
    await R('POST imports/{type}/preview', { by, deny: ['pharmacy', 'accountant'], path: () => '/imports/patients/preview', file: csv, many: true, bad: [[null, ['file']]], vue: 'Pages/Imports/Show' });
    const { pageOf } = await import('./saves-core.mjs');
    const page = await pageOf(by);
    await page.goto('/imports/patients'); await page.locator('[data-file]').setInputFiles({ name: 'people.csv', mimeType: 'text/csv', buffer: Buffer.from(csv[2], 'base64') });
    await page.locator('[data-act=upload]').click(); await page.waitForURL(/token=/); globalThis.importToken = new URL(page.url()).searchParams.get('token');
    await R('POST imports/{type}/commit', { by, deny: ['pharmacy', 'accountant'], path: () => '/imports/patients/commit', body: () => ({ token: token() }), count: ['patients'] });
    // ── one's own ──
    await R('POST branch', { by, deny: false, body: () => ({ branch_id: 1 }), bad: [[{ branch_id: '' }, ['branch_id']]] });
    await R('POST preferences', { by: 'nurse', deny: false, json: true, many: true, body: () => ({ theme: 'light' }), bad: [[{ language: 'fr' }, ['language']]] });
}
