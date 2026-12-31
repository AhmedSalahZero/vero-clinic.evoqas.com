<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import CreditSources from '@/Components/CreditSources.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { listChanges } from '@/lib/listChanges';

const props = defineProps({
    invoice: Object, lines: Array, entries: Array, problems: [Object, Array], can: Object, catalog: Array, doctors: { type: Array, default: () => [] }, packages: { type: Array, default: () => [] }, currencies: Object, clinic: Object, my_limit: Number,
    billing: { type: Object, default: () => ({ paid: 0, credited: 0, due: 0, pay_status: null, payments: [], credit_notes: [], credited_quantity: {}, patient_credit: 0, shift: null, can_collect: false, can_credit_note: false, refund_limit: 500, unlimited_refunds: false }) },
});
const { t, tt, nm, pn } = useT();
const page = usePage();

const clone = (x) => JSON.parse(JSON.stringify(x ?? null));
const inv = ref(clone(props.invoice));
const rows = ref(clone(props.lines));
const probs = ref(Array.isArray(props.problems) ? {} : clone(props.problems) ?? {});
const abilities = ref(clone(props.can));

const typedValues = (i = props.invoice) => ({
    discount_type: i.discount_type, discount_value: i.discount_value || '', discount_reason: i.discount_reason ?? '', notes: i.notes ?? '',
    wht_rate: i.wht_rate, currency: i.currency, exchange_rate: i.exchange_rate, invoice_date: i.invoice_date, doctor_id: i.doctor?.id ?? '',
});
const f = reactive(typedValues());

// After an action the server sends the page again: take it in.
watch(() => [props.invoice, props.lines, props.can, props.problems], () => {
    inv.value = clone(props.invoice); rows.value = clone(props.lines); abilities.value = clone(props.can); probs.value = Array.isArray(props.problems) ? {} : clone(props.problems) ?? {};
    Object.assign(f, typedValues());
    clearTimeout(timer); saveErrors.value = {}; state.value = ''; stopped.value = false;
    list = listChanges(boxes()); last = JSON.stringify(payload());
});

const editable = computed(() => inv.value.status === 'draft');
const insured = computed(() => !!inv.value.insurer);
const foreign = computed(() => f.currency !== props.currencies.main);
const badge = (s) => ({ draft: 'mute', issued: 'ok', cancelled: 'bad' }[s] ?? 'mute');

// ── saving as you type ───────────────────────────────────────────────
// One request at a time, and each one carries the names of the boxes changed here: the lab may add a test to this bill, or another person may work on it, while it is open.
const state = ref('');          // '' | saving | saved | error
const saveErrors = ref({});
const failure = ref('');        // why nothing was saved, when no box is to blame
const stopped = ref(false);     // Issue was pressed and the last change was refused
let timer; let edit = 0; let running = null; let onWay = ''; let last = '';     // last: what the server has. null: nobody knows, the answer was lost
const payload = () => ({
    lines: rows.value.map((l) => (l.package_id ? { package_id: l.package_id, quantity: l.quantity === '' ? null : l.quantity } : { service_id: l.service_id, quantity: l.quantity === '' ? null : l.quantity, covered: l.covered, approval_number: l.approval_number || null })),
    discount_type: f.discount_type, discount_value: f.discount_value === '' ? 0 : f.discount_value, discount_reason: f.discount_reason || null, notes: f.notes || null,
    wht_rate: insured.value ? (f.wht_rate === '' ? null : f.wht_rate) : null, currency: f.currency, exchange_rate: foreign.value && f.exchange_rate !== '' ? f.exchange_rate : null, invoice_date: f.invoice_date,
    ...(inv.value.doctor_fixed ? {} : { doctor_id: f.doctor_id || null }),
});
/** What is typed beside the lines, by the name the server knows it by. The ones of a group are written together. */
const GROUPS = { discount: ['discount_type', 'discount_value', 'discount_reason'], notes: ['notes'], currency: ['currency', 'exchange_rate'], invoice_date: ['invoice_date'], wht_rate: ['wht_rate'] };
/** The boxes others may change too, by name: s5.quantity is service 5, s5#2 the second line of the same service, p3 package 3. */
const boxes = () => {
    const out = {}; const times = {}; const body = payload();
    for (const [name, fields] of Object.entries(GROUPS)) out[name] = fields.map((k) => String(body[k] ?? ''));
    for (const l of rows.value) {
        let key = l.package_id ? `p${l.package_id}` : `s${l.service_id}`;
        times[key] = (times[key] ?? 0) + 1;
        if (times[key] > 1) key += `#${times[key]}`;
        out[`${key}.quantity`] = l.quantity;
        if (!l.package_id) { out[`${key}.covered`] = !!l.covered; out[`${key}.approval_number`] = l.approval_number || null; }
    }
    if (!inv.value.doctor_fixed) out.doctor = f.doctor_id || null;
    return out;
};
let list = listChanges(boxes());
const dirty = () => JSON.stringify(payload()) !== last;
const put = async () => {
    const mine = edit; const body = payload(); const wht = f.wht_rate; const touched = list.touched(boxes());
    state.value = 'saving'; onWay = JSON.stringify(body);
    try {
        const { data } = await window.axios.put(`/invoices/${inv.value.id}`, { ...body, touched }, { timeout: 20000 });
        inv.value = data.invoice; probs.value = Array.isArray(data.problems) ? {} : data.problems; abilities.value = data.can; saveErrors.value = {}; failure.value = ''; stopped.value = false;
        if (f.wht_rate === wht) f.wht_rate = data.invoice.wht_rate;      // another day may bring another payer, with its own rate
        if (mine === edit) {                                             // only if nothing was typed meanwhile
            const now = typedValues(data.invoice);                       // what somebody else chose comes into the boxes that were not changed here
            Object.entries(GROUPS).filter(([name]) => !touched.includes(name)).forEach(([, fields]) => fields.forEach((k) => { f[k] = now[k]; }));
            rows.value = data.lines; f.doctor_id = data.invoice.doctor?.id ?? ''; list.saved(boxes()); state.value = 'saved';
            last = JSON.stringify(payload());
        } else {
            list.saved();
            last = JSON.stringify({ ...body, wht_rate: payload().wht_rate });
        }
        return true;
    } catch (e) {
        const answer = e.response;
        saveErrors.value = answer?.data?.errors ?? {};
        failure.value = !answer || answer.status >= 500 ? t('inv_no_connection') : Object.keys(saveErrors.value).length ? '' : (answer.data?.message ?? '');
        if (!answer || answer.status >= 500) last = null; else list.refused();
        if (mine === edit) state.value = 'error';
        return false;
    }
};
/** Send what is not saved yet, after the request on its way. True when everything is saved. */
const save = async () => {
    clearTimeout(timer);
    while (running) await running;
    if (!dirty()) { state.value = 'saved'; return true; }
    running = put();
    try { return await running; } finally { running = null; onWay = ''; }
};
const touch = () => {
    if (!editable.value) return;
    clearTimeout(timer);
    if (!dirty() && !running) {                                          // back to what is saved
        if (state.value !== 'saved') { state.value = ''; saveErrors.value = {}; failure.value = ''; stopped.value = false; }
        return;
    }
    edit++; state.value = 'saving'; timer = setTimeout(save, 800);
};
last = JSON.stringify(payload());
watch(f, touch, { deep: true });
const reasons = computed(() => [...new Set([...Object.values(saveErrors.value).flat(), failure.value].filter(Boolean))]);
const refused = (name) => saveErrors.value[name]?.[0];
const lineRefused = (i) => Object.entries(saveErrors.value).find(([k]) => k.startsWith(`lines.${i}.`))?.[1]?.[0];
const forgetLines = () => { saveErrors.value = Object.fromEntries(Object.entries(saveErrors.value).filter(([k]) => !k.startsWith('lines.'))); };   // the numbers of the lines moved

// leaving the page: what is not saved yet is sent, and the person is asked only when it was refused before
let erased = false;
const unsaved = () => editable.value && !erased && (dirty() || !!running);
const stopAsking = router.on('before', ({ detail: { visit } }) => {
    if (visit.method !== 'get' || visit.async || visit.prefetch || visit.url.pathname === window.location.pathname || !unsaved()) return;
    if (state.value === 'error' && !window.confirm(t('inv_leave_unsaved'))) return false;
    save();
});
const askBrowser = (e) => { if (unsaved()) e.preventDefault(); };
window.addEventListener('beforeunload', askBrowser);
onBeforeUnmount(() => { clearTimeout(timer); stopAsking?.(); window.removeEventListener('beforeunload', askBrowser); if (unsaved() && JSON.stringify(payload()) !== onWay) save(); });

// ── lines ────────────────────────────────────────────────────────────
const addId = ref('');
const addLine = () => {
    const [kind, id] = String(addId.value).split(':');
    if (kind === 'p') {
        const k = props.packages.find((c) => c.id === Number(id));
        if (!k) return;
        const ex = rows.value.find((l) => l.package_id === k.id);
        if (ex) ex.quantity = Math.min(20, (Number(ex.quantity) || 0) + 1);
        else rows.value.push({ id: null, service_id: null, package_id: k.id, package_sessions: k.sessions, name: k.name, name_ar: k.name_ar, quantity: 1, unit_price: k.price, standard_price: k.price, covered: false, needs_approval: false, approval_number: '', taxable: k.taxable, amount: k.price, discount: 0, vat: 0, total: k.price });
    } else {
        const s = props.catalog.find((c) => c.id === Number(id));
        if (!s) return;
        const ex = rows.value.find((l) => l.service_id === s.id && !l.package_id);
        if (ex) ex.quantity = (Number(ex.quantity) || 0) + 1;
        else rows.value.push({ id: null, service_id: s.id, package_id: null, name: s.name, name_ar: s.name_ar, quantity: 1, unit_price: s.price, standard_price: s.price, covered: true, needs_approval: false, approval_number: '', taxable: s.taxable, amount: s.price, discount: 0, vat: 0, total: s.price });
    }
    addId.value = '';
    forgetLines();
    touch();
};
const dropLine = (i) => { rows.value.splice(i, 1); forgetLines(); touch(); };

// currency: choosing another one pre-fills the last rate used for it
const chooseCurrency = (code) => { f.currency = code; f.exchange_rate = code === props.currencies.main ? 1 : (props.currencies.rates?.[code] ?? ''); };

// ── actions ──────────────────────────────────────────────────────────
const print = () => window.print();
const busy = ref(false);
/** The buttons work on the bill as it is on the screen: what is not saved yet goes first, and when it is refused nothing else is sent. */
const afterSaving = async (act, issuing = false) => {
    if (busy.value) return;
    busy.value = true;
    if ((dirty() || running) && !(await save())) { busy.value = false; stopped.value = issuing; return; }
    act({ preserveScroll: !issuing, onFinish: () => (busy.value = false) });
};
const issue = () => afterSaving((o) => router.post(`/invoices/${inv.value.id}/issue`, {}, o), true);
const refreshFromVisit = () => afterSaving((o) => router.post(`/invoices/${inv.value.id}/refresh`, {}, o));
const approve = () => afterSaving((o) => router.post(`/invoices/${inv.value.id}/approve-discount`, {}, o));
const askDraft = ref(false);
const sent = ref(false);
const once = (options) => ({ onStart: () => (sent.value = true), onFinish: () => (sent.value = false), ...options });
const toDraft = () => sent.value || router.post(`/invoices/${inv.value.id}/draft`, {}, once({ onSuccess: () => (askDraft.value = false) }));
const backToDraft = () => (abilities.value.makes_new ? (askDraft.value = true) : toDraft());   // one of an earlier month is cancelled and copied: say so first
const destroy = () => { erased = true; router.delete(`/invoices/${inv.value.id}`, { onError: () => (erased = false) }); };
const cancelling = ref(false);
const reason = ref('');
const doCancel = () => sent.value || router.post(`/invoices/${inv.value.id}/cancel`, { reason: reason.value }, once({ onSuccess: () => (cancelling.value = false) }));

// ── payments, voiding and credit notes ──
const METHODS = [['cash', 'cash'], ['card', 'card'], ['wallet', 'phone'], ['transfer', 'building']];
const paying = ref(false);
const pf = useForm({ method: 'cash', amount: '', credit_amount: '', currency: props.currencies.main, exchange_rate: '', reference: '' });
const payForeign = computed(() => pf.currency !== props.currencies.main);
const cents = (x) => Math.round(Number((x * 100).toFixed(6))) / 100;
// what is left, in the chosen currency: at the bill's own rate in the bill's currency, else at the rate typed. Empty while there is no rate, and never over an amount the person typed
let amountTyped = false;
const suggested = () => {
    const rate = !payForeign.value ? 1 : pf.currency === inv.value.currency ? inv.value.exchange_rate : Number(pf.exchange_rate);
    return rate > 0 ? cents(Math.max(0, props.billing.due - (Number(pf.credit_amount) || 0)) / rate) || '' : '';
};
const suggest = () => { if (!amountTyped) pf.amount = suggested(); };
const startPay = () => {
    Object.assign(pf, { method: 'cash', amount: props.billing.due, credit_amount: '', currency: props.currencies.main, exchange_rate: '', reference: '' });
    pf.clearErrors(); amountTyped = false; paying.value = true;
};
const choosePayCurrency = (c) => { pf.currency = c; pf.exchange_rate = c === props.currencies.main ? '' : (props.currencies.rates?.[c] ?? ''); suggest(); };
const submitPay = () => pf.post(`/invoices/${inv.value.id}/payments`, { preserveScroll: true, onSuccess: () => (paying.value = false) });

const voiding = ref(null);
const voidReason = ref('');
const doVoid = () => router.post(`/payments/${voiding.value.id}/void`, { reason: voidReason.value }, { preserveScroll: true, onSuccess: () => { voiding.value = null; voidReason.value = ''; } });

const crediting = ref(false);
const cf = useForm({ lines: [], reason: '', settlement: '' });
const creditRows = computed(() => rows.value.map((l) => ({ ...l, credited: props.billing.credited_quantity?.[l.id] ?? 0, left: l.quantity - (props.billing.credited_quantity?.[l.id] ?? 0) })));
const creditQty = reactive({});
const startCredit = () => { Object.assign(cf, { lines: [], reason: '', settlement: '' }); cf.clearErrors(); Object.keys(creditQty).forEach((k) => delete creditQty[k]); crediting.value = true; };
const estimate = computed(() => creditRows.value.reduce((sum, l) => sum + (Number(creditQty[l.id]) > 0 ? (l.total * Math.min(Number(creditQty[l.id]), l.left)) / l.quantity : 0), 0));
const overpaid = computed(() => Math.max(0, props.billing.paid - (inv.value.patient_share - props.billing.credited - estimate.value)));
const submitCredit = () => {
    cf.lines = creditRows.value.filter((l) => Number(creditQty[l.id]) > 0).map((l) => ({ invoice_line_id: l.id, quantity: Number(creditQty[l.id]) }));
    cf.post(`/invoices/${inv.value.id}/credit-notes`, { preserveScroll: true, onSuccess: () => (crediting.value = false) });
};
const payBadge = (s) => ({ unpaid: 'warn', partial: 'info', paid: 'ok', insurer: 'teal', free: 'mute' }[s] ?? 'mute');

const serverErrors = computed(() => Object.values(page.props?.errors ?? {}));
const problemList = computed(() => Object.values(probs.value ?? {}));
const lineTotal = (l) => l.total ?? l.amount;
const accountTotal = (e, side) => e.lines.reduce((s, l) => s + l[side], 0);
</script>

<template>
    <Head :title="`${t('inv_invoice')} ${inv.number ?? ''}`" />
    <PageHeader class="no-print" :title="inv.number ?? t('inv_no_number')" :subtitle="`${inv.patient ? pn(inv.patient) : nm(inv.insurer)} · ${inv.invoice_date}`">
        <Link href="/invoices" class="btn ghost">{{ t('inv_back') }}</Link>
        <Link v-if="inv.patient" :href="`/patients/${inv.patient.id}`" class="btn line">{{ pn(inv.patient) }}</Link>
        <button type="button" class="btn line" @click="print"><Icon name="print" size="sm" />{{ t('inv_print') }}</button>
    </PageHeader>

    <div class="grid g-21" :inert="busy || null">
        <div class="col" style="gap:16px;min-width:0">
            <div v-if="editable" class="note no-print" role="status"><Icon name="info" size="sm" /><span>{{ t('inv_draft_hint') }}<template v-if="inv.number"> {{ t('inv_draft_has_number', { number: inv.number }) }}</template></span></div>
            <div v-if="inv.status === 'cancelled'" class="note bad no-print" role="status"><Icon name="alert" size="sm" /><span>{{ t('inv_cancelled_note', { at: inv.cancelled_at, reason: inv.cancel_reason }) }}</span></div>

            <!-- the services and the choices, while it is a draft -->
            <Card v-if="editable" class="no-print" :title="t('inv_lines')" acc="blue">
                <div class="tw" style="border:0;box-shadow:none">
                    <table class="tbl dense">
                        <thead><tr><th>{{ t('inv_service') }}</th><th class="num">{{ t('inv_qty') }}</th><th class="num">{{ t('inv_price') }}</th><th class="num">{{ t('inv_amount') }}</th><th v-if="insured">{{ t('inv_covered') }}</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in rows" :key="i">
                                <td><b>{{ nm(l) }}</b><span v-if="l.package_id" class="xs mute"> · {{ t('inv_pkg_sessions', { n: l.package_sessions }) }}</span>
                                    <div v-if="insured && l.needs_approval && l.covered" class="row" style="gap:6px;margin-top:4px"><span class="bd warn nodot">{{ t('inv_needs_approval') }}</span>
                                        <input v-model="l.approval_number" class="inp sm" style="width:130px" dir="ltr" :placeholder="t('inv_approval_no')" :aria-label="t('inv_approval_no')" @input="touch()"></div></td>
                                <td class="num"><input v-model.number="l.quantity" class="inp sm qty" :aria-label="t('inv_qty')" type="number" min="1" max="99" @input="touch()"><div v-if="lineRefused(i)" class="err" style="max-width:130px;margin-inline-start:auto;white-space:normal">{{ lineRefused(i) }}</div></td>
                                <td class="num" dir="ltr">{{ money(l.unit_price) }}</td>
                                <td class="num" dir="ltr"><b>{{ money(l.quantity * l.unit_price) }}</b></td>
                                <td v-if="insured"><button v-if="!l.package_id" type="button" class="sw" :class="{ on: l.covered }" role="switch" :aria-checked="l.covered" :aria-label="t('inv_covered')" :title="l.covered ? '' : t('inv_patient_pays')" @click="l.covered = !l.covered; touch()"></button></td>
                                <td class="num"><button type="button" class="ib" :aria-label="t('vs_remove')" @click="dropLine(i)"><Icon name="trash" size="sm" /></button></td>
                            </tr>
                            <tr v-if="!rows.length"><td :colspan="insured ? 6 : 5" class="mute" style="text-align:center;padding:18px">{{ t('vs_svc_none') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="row mt" style="gap:8px">
                    <select v-model="addId" class="inp sm" :aria-label="t('inv_add_service')"><option value="">{{ t('inv_add_service') }}…</option>
                        <option v-for="c in catalog" :key="'s' + c.id" :value="'s:' + c.id">{{ nm(c) }} — {{ money(c.price) }}</option>
                        <optgroup v-if="packages.length" :label="t('inv_add_package')"><option v-for="k in packages" :key="'p' + k.id" :value="'p:' + k.id">{{ nm(k) }} · {{ t('inv_pkg_sessions', { n: k.sessions }) }} — {{ money(k.price) }}</option></optgroup></select>
                    <button type="button" class="btn soft sm" :disabled="!addId" @click="addLine"><Icon name="plus" size="sm" />{{ t('vs_add') }}</button>
                    <button v-if="inv.visit_id" type="button" class="btn ghost sm" @click="refreshFromVisit">{{ t('inv_refresh') }}</button>
                </div>
            </Card>

            <Card v-if="editable" class="no-print" :title="t('inv_discount')" acc="amber">
                <div class="form">
                    <div class="fld"><label>{{ t('inv_discount') }}</label>
                        <div class="row" style="gap:8px"><div class="seg"><button type="button" :class="{ on: f.discount_type === 'percent' }" @click="f.discount_type = 'percent'">%</button><button type="button" :class="{ on: f.discount_type === 'amount' }" @click="f.discount_type = 'amount'">{{ t('inv_discount_amt') }}</button></div>
                            <input v-model="f.discount_value" class="inp" type="number" min="0" step="0.01" dir="ltr"></div><div v-if="refused('discount_value')" class="err">{{ refused('discount_value') }}</div></div>
                    <div class="fld"><label>{{ t('inv_discount_reason') }}</label><input v-model="f.discount_reason" class="inp"><div v-if="saveErrors.discount_reason" class="err">{{ saveErrors.discount_reason[0] }}</div></div>
                    <div v-if="inv.discount_amount > 0" class="fld full row" style="gap:10px">
                        <span class="small mute" dir="ltr">{{ inv.discount_percent }}% = {{ money(inv.discount_amount) }}</span>
                        <span v-if="inv.discount_approved" class="bd ok">{{ t('inv_discount_approved') }}</span>
                        <button v-if="abilities.approve_discount" type="button" class="btn soft sm" @click="approve">{{ t('inv_discount_approve') }}</button>
                    </div>
                </div>
            </Card>

            <Card v-if="editable" class="no-print" :title="t('inv_notes')" acc="teal">
                <div class="form">
                    <div class="fld"><label>{{ t('inv_date') }}</label><input v-model="f.invoice_date" class="inp" type="date" dir="ltr"><div v-if="saveErrors.invoice_date" class="err">{{ saveErrors.invoice_date[0] }}</div></div>
                    <div v-if="doctors.length || inv.doctor" class="fld"><label for="inv-doctor">{{ t('inv_doctor') }}</label>
                        <div v-if="inv.doctor_fixed">{{ inv.doctor?.name ?? '—' }}</div>
                        <template v-else><select id="inv-doctor" v-model="f.doctor_id" class="inp"><option value="">—</option><option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option></select>
                            <div class="hint">{{ t('inv_doctor_hint') }}</div></template><div v-if="refused('doctor_id')" class="err">{{ refused('doctor_id') }}</div></div>
                    <div v-if="currencies.extra.length" class="fld"><label>{{ t('inv_currency') }}</label>
                        <select :value="f.currency" class="inp" @change="chooseCurrency($event.target.value)"><option :value="currencies.main">{{ currencies.main }}</option><option v-for="c in currencies.extra" :key="c" :value="c">{{ c }}</option></select><div v-if="refused('currency')" class="err">{{ refused('currency') }}</div></div>
                    <div v-if="foreign" class="fld"><label>{{ t('inv_rate', { main: currencies.main, code: f.currency }) }}</label><input v-model="f.exchange_rate" class="inp" type="number" min="0" step="0.0001" dir="ltr">
                        <div class="hint">{{ t('inv_rate_hint') }}</div><div v-if="saveErrors.exchange_rate" class="err">{{ saveErrors.exchange_rate[0] }}</div></div>
                    <div v-if="insured" class="fld"><label>{{ t('inv_wht') }}</label><input v-model="f.wht_rate" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><div class="hint">{{ t('inv_wht_hint') }}</div></div>
                    <div class="fld full"><label>{{ t('inv_notes') }}</label><textarea v-model="f.notes" class="inp"></textarea></div>
                </div>
                <div class="xs mute" style="margin-top:6px;min-height:16px" role="status"><template v-if="state === 'saving'">{{ t('inv_saving') }}</template><template v-else-if="state === 'saved'">{{ t('inv_saved') }}</template><span v-else-if="state === 'error'" class="neg">{{ t('inv_not_saved') }}</span></div>
            </Card>

            <!-- the invoice on paper -->
            <div class="paper">
                <div class="hd">
                    <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b>
                        <div v-if="clinic.branch" class="small">{{ nm(clinic.branch) }}</div>
                        <div v-if="clinic.tax_number" class="small">{{ t('inv_tax_no') }}: <span dir="ltr">{{ clinic.tax_number }}</span></div>
                        <div v-if="clinic.phone" class="small" dir="ltr">{{ clinic.phone }}</div></div>
                    <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t('inv_invoice') }}</div>
                        <b style="font-size:18px" dir="ltr">{{ inv.number ?? t('inv_status_draft') }}</b><div class="small" dir="ltr">{{ inv.invoice_date }}</div>
                        <div v-if="inv.status !== 'issued'" class="small b">{{ t('inv_status_' + inv.status) }}</div></div>
                </div>
                <div class="small" style="margin-top:14px;display:flex;gap:30px;flex-wrap:wrap">
                    <div v-if="inv.patient">{{ t('inv_bill_to') }}<br><b>{{ pn(inv.patient) }}</b><br><span dir="ltr">{{ inv.patient.code }}</span></div>
                    <div v-if="inv.doctor">{{ t('inv_doctor') }}<br><b>{{ inv.doctor.name }}</b></div>
                    <div>{{ t('inv_payer') }}<br><b>{{ inv.insurer ? nm(inv.insurer) : t('inv_self_pay') }}</b><template v-if="inv.copay_percent !== null"><br><span dir="ltr">{{ t('inv_copay', { n: inv.copay_percent }) }}</span></template></div>
                </div>
                <div class="tw-paper"><table class="mt">
                    <thead><tr><th>{{ t('inv_service') }}</th><th class="num">{{ t('inv_qty') }}</th><th class="num">{{ t('inv_price') }}</th><th class="num">{{ t('inv_line_total') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="(l, i) in rows" :key="'p' + i"><td>{{ nm(l) }}<span v-if="l.package_id" class="xs"> · {{ t('inv_pkg_sessions', { n: l.package_sessions }) }}</span><span v-else-if="insured && !l.covered" class="xs"> ({{ t('inv_patient_pays') }})</span></td><td class="num">{{ l.quantity }}</td><td class="num" dir="ltr">{{ money(l.unit_price) }}</td><td class="num" dir="ltr">{{ money(lineTotal(l)) }}</td></tr>
                    </tbody>
                </table></div>
                <div class="tots" dir="ltr">
                    <div><span>{{ t('inv_subtotal') }}</span><span>{{ money(inv.subtotal) }}</span></div>
                    <div v-if="inv.discount_amount > 0"><span>{{ t('inv_discount_row') }}</span><span>− {{ money(inv.discount_amount) }}</span></div>
                    <div v-if="inv.vat_amount > 0"><span>{{ t('inv_vat', { rate: inv.vat_rate }) }}</span><span>{{ money(inv.vat_amount) }}</span></div>
                    <div class="total"><span>{{ t('inv_total') }}</span><span>{{ money(inv.total) }} {{ currencies.main }}</span></div>
                    <div v-if="inv.total_foreign !== null"><span>{{ t('inv_total_foreign', { code: inv.currency, rate: inv.exchange_rate }) }}</span><span>{{ money(inv.total_foreign) }} {{ inv.currency }}</span></div>
                    <div v-if="insured"><span>{{ t('inv_patient_share') }}</span><span>{{ money(inv.patient_share) }}</span></div>
                    <div v-if="insured"><span>{{ t('inv_insurer_share', { insurer: nm(inv.insurer) }) }}</span><span>{{ money(inv.insurer_share) }}</span></div>
                    <div v-if="insured && inv.wht_amount > 0" class="small"><span>{{ t('inv_wht_row') }} ({{ inv.wht_rate }}%)</span><span>{{ money(inv.wht_amount) }}</span></div>
                </div>
                <div v-if="inv.notes" class="small" style="margin-top:14px">{{ inv.notes }}</div>
                <div class="small" style="margin-top:22px;text-align:center">{{ t('inv_thanks') }}</div>
            </div>
        </div>

        <div class="col sticky no-print" style="gap:16px">
            <Card :title="t('inv_invoice')" acc="green">
                <div class="row" style="gap:8px;flex-wrap:wrap"><span class="bd" :class="badge(inv.status)">{{ t('inv_status_' + inv.status) }}</span><b dir="ltr">{{ inv.number ?? '—' }}</b></div>
                <dl class="kv mt">
                    <dt>{{ t('inv_total') }}</dt><dd dir="ltr"><b>{{ money(inv.total) }} {{ currencies.main }}</b></dd>
                    <dt>{{ t('inv_patient_share') }}</dt><dd dir="ltr">{{ money(inv.patient_share) }}</dd>
                    <template v-if="insured"><dt>{{ t('inv_insurer_short') }}</dt><dd dir="ltr">{{ money(inv.insurer_share) }}</dd></template>
                </dl>

                <div v-if="editable && (problemList.length || serverErrors.length)" class="note bad" role="alert" style="margin-top:12px"><Icon name="alert" size="sm" />
                    <div><b>{{ t('inv_problems') }}</b><div v-for="(p, k) in [...new Set([...problemList, ...serverErrors])]" :key="k" class="small">• {{ p }}</div></div></div>

                <div v-if="!editable && serverErrors.length" class="note bad" role="alert" style="margin-top:12px"><Icon name="alert" size="sm" /><div><div v-for="(m, k) in [...new Set(serverErrors)]" :key="k" class="small">{{ m }}</div></div></div>

                <div v-if="editable && state === 'error'" class="note bad" role="alert" data-not-saved style="margin-top:12px"><Icon name="alert" size="sm" />
                    <div><b>{{ t(stopped ? 'inv_not_issued' : 'inv_not_saved') }}</b><div v-for="m in reasons" :key="m" class="small">{{ m }}</div>
                        <button type="button" class="btn line sm" style="margin-top:8px" @click="save">{{ t('try_again') }}</button></div></div>

                <div class="col" style="gap:8px;margin-top:14px">
                    <button v-if="editable" type="button" class="btn green" style="height:44px" :disabled="busy || !rows.length" @click="issue"><Icon name="check" size="sm" />{{ t('inv_issue') }}</button>
                    <button v-if="abilities.change_issued" type="button" class="btn line" @click="backToDraft">{{ t('inv_back_to_draft') }}</button>
                    <button v-if="abilities.change_issued || abilities.cancel_draft" type="button" class="btn line" @click="cancelling = true">{{ t('inv_cancel') }}</button>
                    <button v-if="abilities.delete" type="button" class="btn ghost" @click="destroy">{{ t('inv_delete') }}</button>
                </div>
            </Card>

            <Card v-if="inv.status === 'issued'" :title="t('py_payments')" acc="teal">
                <div class="row" style="gap:8px;flex-wrap:wrap"><span class="bd" :class="payBadge(billing.pay_status)">{{ t('py_status_' + billing.pay_status) }}</span></div>
                <dl class="kv mt">
                    <dt>{{ t('inv_patient_share') }}</dt><dd dir="ltr">{{ money(inv.patient_share) }}</dd>
                    <dt>{{ t('py_paid') }}</dt><dd dir="ltr">{{ money(billing.paid) }}</dd>
                    <template v-if="billing.credited > 0"><dt>{{ t('cn_list') }}</dt><dd dir="ltr">− {{ money(billing.credited) }}</dd></template>
                    <dt>{{ t('py_due') }}</dt><dd dir="ltr"><b :class="{ neg: billing.due > 0 }">{{ money(billing.due) }}</b></dd>
                </dl>
                <div class="col" style="gap:8px;margin-top:12px">
                    <button v-if="billing.can_collect" type="button" class="btn green" @click="startPay"><Icon name="cash" size="sm" />{{ t('py_collect') }}</button>
                    <Link v-if="billing.can_collect && !billing.shift" href="/cashier" class="btn line sm">{{ t('py_open_shift') }}</Link>
                    <button v-if="billing.can_credit_note" type="button" class="btn line" @click="startCredit">{{ t('cn_new') }}</button>
                </div>
                <div v-for="p in billing.payments" :key="p.id" class="payrow" :class="{ 'is-off': p.status === 'voided' }">
                    <div class="row" style="gap:6px;flex-wrap:wrap"><Link :href="`/payments/${p.id}`" class="b" dir="ltr">{{ p.number }}</Link><span class="xs mute">{{ t('py_t_' + p.type) }} · {{ t('py_m_' + p.method) }}</span>
                        <span v-if="p.status === 'voided'" class="bd bad nodot">{{ t('py_voided') }}</span></div>
                    <div class="row small" style="gap:8px"><span class="mute" dir="ltr">{{ p.paid_at }}</span><span class="sp"></span><b dir="ltr" :class="{ neg: p.type === 'refund' }">{{ p.type === 'refund' ? '−' : '' }}{{ money(p.amount) }}</b></div>
                    <div v-if="p.amount_foreign !== null" class="xs mute" dir="ltr">{{ money(p.amount_foreign) }} {{ p.currency }} × {{ p.exchange_rate }}<template v-if="p.fx !== 0"> · {{ t('py_fx') }} {{ p.fx > 0 ? '+' : '' }}{{ money(p.fx) }}</template></div>
                    <button v-if="p.can_void" type="button" class="btn ghost xs" @click="voiding = p">{{ t('py_void') }}</button>
                </div>
                <div v-if="!billing.payments.length" class="small mute" style="margin-top:10px">{{ t('py_none') }}</div>
                <div v-if="billing.credit_notes.length" style="margin-top:12px"><div class="xs mute">{{ t('cn_list') }}</div>
                    <div v-for="c in billing.credit_notes" :key="c.id" class="payrow"><div class="row" style="gap:6px"><component :is="c.can_open !== false ? Link : 'span'" :href="c.can_open !== false ? `/credit-notes/${c.id}` : undefined" class="b" dir="ltr">{{ c.number }}</component><span class="sp"></span><b dir="ltr">− {{ money(c.total) }}</b></div><div class="xs mute">{{ c.reason }}</div></div></div>
            </Card>

            <Card v-if="billing.insurer && inv.status === 'issued'" :title="t('inv_insurer_card')" acc="blue">
                <div class="row" style="gap:8px;flex-wrap:wrap"><b>{{ nm(inv.insurer) }}</b>
                    <span v-if="billing.insurer.claim" class="bd nodot" :class="{ draft: 'mute', submitted: 'info', pending: 'warn', approved: 'teal', rejected: 'bad', settled: 'ok' }[billing.insurer.claim.status]">{{ t('inv_in_claim') }}: {{ t('cl_status_' + billing.insurer.claim.status) }}</span>
                    <span v-else class="bd mute nodot">{{ t('inv_not_claimed') }}</span></div>
                <dl class="kv mt">
                    <dt>{{ t('inv_ins_share') }}</dt><dd dir="ltr">{{ money(billing.insurer.share) }}</dd>
                    <template v-if="billing.insurer.credited > 0"><dt>{{ t('inv_ins_credited') }}</dt><dd dir="ltr">− {{ money(billing.insurer.credited) }}</dd></template>
                    <dt>{{ t('inv_ins_paid') }}</dt><dd dir="ltr">{{ money(billing.insurer.paid) }}</dd>
                    <template v-if="billing.insurer.written_off > 0"><dt>{{ t('inv_ins_written_off') }}</dt><dd dir="ltr">{{ money(billing.insurer.written_off) }}</dd></template>
                    <dt>{{ t('inv_ins_due') }}</dt><dd dir="ltr"><b>{{ money(billing.insurer.due) }}</b></dd>
                    <template v-if="billing.insurer.wht_amount > 0"><dt>{{ t('inv_ins_wht') }}</dt><dd dir="ltr">{{ money(billing.insurer.wht_amount) }}</dd></template>
                </dl>
                <Link v-if="billing.insurer.claim && billing.insurer.can_open_claims" :href="`/claims/${billing.insurer.claim.id}`" class="btn line sm" style="margin-top:12px">{{ t('inv_open_claim') }}</Link>
            </Card>

            <Card :title="t('inv_entry')" acc="violet">
                <div class="small mute" style="margin-bottom:8px">{{ t('inv_entry_auto') }}</div>
                <div v-for="e in entries" :key="e.id" class="jv">
                    <div class="row" style="gap:6px;flex-wrap:wrap"><b dir="ltr">{{ e.number }}</b><span class="xs mute" dir="ltr">{{ e.date }}</span><span v-if="e.reverses" class="bd warn nodot">{{ t('inv_entry_reversal') }}</span></div>
                    <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('inv_account') }}</th><th class="num">{{ t('inv_debit') }}</th><th class="num">{{ t('inv_credit') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(l, k) in e.lines" :key="k"><td><span class="xs mute" dir="ltr">{{ l.code }}</span> {{ nm(l) }}</td><td class="num" dir="ltr">{{ l.debit ? money(l.debit) : '' }}</td><td class="num" dir="ltr">{{ l.credit ? money(l.credit) : '' }}</td></tr>
                            <tr class="b"><td></td><td class="num" dir="ltr">{{ money(accountTotal(e, 'debit')) }}</td><td class="num" dir="ltr">{{ money(accountTotal(e, 'credit')) }}</td></tr>
                        </tbody></table></div>
                </div>
                <div v-if="!entries.length" class="small mute">{{ t('inv_entry_none') }}</div>
            </Card>
        </div>
    </div>

    <Modal v-if="cancelling" class="no-print" @close="cancelling = false">
        <form class="mdl" @submit.prevent="doCancel" novalidate>
            <div class="mh"><h3>{{ t('inv_cancel') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="cancelling = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="fld"><label>{{ t('inv_cancel_reason') }}</label><input v-model="reason" class="inp" required></div><FieldError of="reason invoice invoice_date refused" /></div>
            <div class="mf"><button class="btn line" type="button" @click="cancelling = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!reason.trim() || sent">{{ t('inv_cancel_confirm') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="askDraft" class="no-print" @close="askDraft = false">
        <form class="mdl" @submit.prevent="toDraft" novalidate>
            <div class="mh"><h3>{{ t('inv_back_to_draft') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="askDraft = false"><Icon name="x" /></button></div>
            <div class="mc"><p>{{ t('inv_makes_new', { number: inv.number }) }}</p><FieldError of="invoice invoice_date refused" /></div>
            <div class="mf"><button class="btn line" type="button" @click="askDraft = false">{{ t('back') }}</button><button class="btn" type="submit" :disabled="sent">{{ t('inv_makes_new_confirm') }}</button></div>
        </form>
    </Modal>

    <!-- collect a payment -->
    <Modal v-if="paying" class="no-print" @close="paying = false">
        <form class="mdl" @submit.prevent="submitPay" novalidate>
            <div class="mh"><h3>{{ t('py_collect') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="paying = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="row mb" style="justify-content:space-between"><span class="mute">{{ t('py_balance') }}</span><b style="font-size:22px" dir="ltr">{{ money(billing.due) }} {{ currencies.main }}</b></div>
                <div v-if="!billing.shift" class="note" role="alert"><Icon name="alert" size="sm" /><span>{{ t('py_no_shift') }} <Link href="/cashier" class="b">{{ t('py_open_shift') }}</Link></span></div>
                <div class="chips" style="margin:12px 0"><button v-for="[k, icon] in METHODS" :key="k" type="button" class="chip" :class="{ on: pf.method === k }" @click="pf.method = k"><Icon :name="icon" size="sm" />{{ t('py_m_' + k) }}</button></div>
                <div v-if="pf.errors.method" class="err">{{ pf.errors.method }}</div>
                <div class="form">
                    <div class="fld"><label>{{ t('py_amount') }}</label><input v-model="pf.amount" class="inp" type="number" min="0" step="0.01" dir="ltr" @input="amountTyped = pf.amount !== ''"><div v-if="pf.errors.amount" class="err">{{ pf.errors.amount }}</div></div>
                    <div v-if="currencies.extra.length" class="fld"><label>{{ t('py_currency') }}</label>
                        <select :value="pf.currency" class="inp" @change="choosePayCurrency($event.target.value)"><option :value="currencies.main">{{ currencies.main }}</option><option v-for="c in currencies.extra" :key="c" :value="c">{{ c }}</option></select></div>
                    <div v-if="payForeign" class="fld"><label>{{ t('py_rate', { main: currencies.main, code: pf.currency }) }}</label><input v-model="pf.exchange_rate" class="inp" type="number" min="0" step="0.0001" dir="ltr" @input="suggest"><div v-if="pf.errors.exchange_rate" class="err">{{ pf.errors.exchange_rate }}</div></div>
                    <div class="fld"><label>{{ t('py_reference') }}</label><input v-model="pf.reference" class="inp" dir="ltr"></div>
                    <div v-if="billing.patient_credit > 0" class="fld"><label>{{ t('py_use_credit') }} ({{ money(billing.patient_credit) }})</label><input v-model="pf.credit_amount" class="inp" type="number" min="0" step="0.01" dir="ltr" @input="suggest">
                        <div class="hint">{{ t('py_credit_hint') }}</div><div v-if="pf.errors.credit_amount" class="err">{{ pf.errors.credit_amount }}</div></div>
                </div>
                <CreditSources :sources="billing.credit_sources" />
                <div v-if="pf.errors.shift" class="err" style="margin-top:8px">{{ pf.errors.shift }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="paying = false">{{ t('cancel') }}</button><button class="btn green" type="submit" :disabled="pf.processing"><Icon name="check" size="sm" />{{ t('py_record') }}</button></div>
        </form>
    </Modal>

    <!-- void a payment -->
    <Modal v-if="voiding" class="no-print" @close="voiding = null">
        <form class="mdl" @submit.prevent="doVoid" novalidate>
            <div class="mh"><h3>{{ t('py_void') }} — <span dir="ltr">{{ voiding.number }}</span></h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="voiding = null"><Icon name="x" /></button></div>
            <div class="mc"><div class="fld"><label>{{ t('py_void_reason') }}</label><input v-model="voidReason" class="inp" required><FieldError of="reason payment shift" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="voiding = null">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!voidReason.trim()">{{ t('py_void_confirm') }}</button></div>
        </form>
    </Modal>

    <!-- credit note / refund -->
    <Modal v-if="crediting" class="no-print" @close="crediting = false">
        <form class="mdl w" @submit.prevent="submitCredit" novalidate>
            <div class="mh"><h3>{{ t('cn_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="crediting = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="b mb">{{ t('cn_pick') }}</div>
                <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('inv_service') }}</th><th class="num">{{ t('inv_qty') }}</th><th class="num">{{ t('cn_qty') }}</th></tr></thead>
                    <tbody><tr v-for="l in creditRows" :key="l.id"><td>{{ nm(l) }}</td><td class="num">{{ l.quantity }}<span class="xs mute"> ({{ t('cn_left', { n: l.left }) }})</span></td>
                        <td class="num"><input v-model.number="creditQty[l.id]" class="inp sm qty" :aria-label="`${t('cn_qty')}: ${nm(l)}`" type="number" min="0" :max="l.left" :disabled="l.left === 0"></td></tr></tbody></table></div>
                <div class="row mt"><b>{{ t('cn_total') }}</b><span class="sp"></span><b dir="ltr">{{ money(estimate) }} {{ currencies.main }}</b></div>
                <div class="form mt">
                    <div class="fld full"><label>{{ t('cn_reason') }}</label><input v-model="cf.reason" class="inp"><div v-if="cf.errors.reason" class="err">{{ cf.errors.reason }}</div></div>
                    <div v-if="overpaid > 0.004" class="fld full"><label>{{ t('cn_settle', { amount: money(overpaid) }) }}</label>
                        <div class="chips"><button v-for="k in ['cash', 'bank', 'credit']" :key="k" type="button" class="chip" :class="{ on: cf.settlement === k }" @click="cf.settlement = k">{{ t('cn_settle_' + k) }}</button></div>
                        <div v-if="cf.errors.settlement" class="err">{{ cf.errors.settlement }}</div></div>
                </div>
                <div v-if="cf.errors.lines" class="err" style="margin-top:8px">{{ cf.errors.lines }}</div><div v-if="cf.errors.shift" class="err">{{ cf.errors.shift }}</div>
                <div class="note info" style="margin-top:12px"><Icon name="info" size="sm" /><span>{{ t('cn_note_about', { limit: money(billing.refund_limit) }) }}</span></div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="crediting = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="cf.processing || estimate <= 0 || !cf.reason.trim()">{{ t('cn_issue') }}</button></div>
        </form>
    </Modal>
</template>

