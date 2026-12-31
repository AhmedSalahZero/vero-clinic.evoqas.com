<script setup>
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';
import { ageText } from '@/lib/age';
import { byDrug, strip } from '@/lib/drugRows';
import { money } from '@/lib/format';
import { listChanges } from '@/lib/listChanges';

const props = defineProps({
    visit: Object, patient: Object, vitals: Object, diagnoses: Array, prescriptions: Array, alerts: [Object, Array], services: Array, orders: Array,
    catalog: Array, previous: Object, features: Object, currency: String, clinic: Object, follow_up_choices: Array, sick_leave_choices: Array,
    tab: { type: String, default: 'c' }, can_edit: { type: Boolean, default: true },   // false: a visit of another branch, to read only
});
const { t, tt, nm, pn } = useT();

const finished = computed(() => props.visit.status === 'finished');
const readonly = computed(() => finished.value || !props.can_edit);
const [tab, openTab] = useTab(['c', 'o', 'r', 'b'], props.tab);
const TABS = [['c', 'vs_tab_c'], ['o', 'vs_tab_o'], ['r', 'vs_tab_r'], ['b', 'vs_tab_b']];
const COLORS = ['var(--c1)', 'var(--c2)', 'var(--c3)', 'var(--c4)', 'var(--c5)', 'var(--c6)', 'var(--c7)', 'var(--c8)'];
const initials = computed(() => pn(props.patient).replace(/^(Dr\.|د\.)\s*/, '').split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase());

// ── saving as you type ───────────────────────────────────────────────
/* A nurse and a doctor may have the same visit open, so each save also says what was changed HERE (`touched` rows, `was` boxes) and the server writes only that.
   One request at a time for the whole page: the answers come in the order of the changes, and an answer never replaces something typed after it was asked for. */
const WAIT = 900;
const TIMEOUT = 20000;
const savedAt = ref('');
const savers = [];
let line = Promise.resolve();
let gone = false;                                                    // the page was left: what is not saved yet is still sent

const reason = (e) => {
    const { status, data } = e.response ?? {};
    if (status === 401 || status === 419) return { kind: 'out', why: t('vs_signed_out') };
    if (!status || status >= 500 || status === 429) return { kind: 'lost', why: t('vs_no_answer') };
    const why = [...new Set(Object.values(data?.errors ?? {}).flat())].join(' ');
    return why ? { kind: 'refused', why } : { kind: 'closed', why: data?.message ?? '' };          // finished from another screen: the visit itself is refused, not a box
};

/** `payload` gives null when nothing changed. `saved(answer, newer)`: newer = something was typed after the request left. `refused(answer)`: true = put right here, send once more. */
function saver({ tab: of, method, url, payload, saved, refused }) {
    let timer;
    const s = reactive({ tab: of, dirty: false, sending: false, failed: null });
    const request = async (again) => {
        s.dirty = false;
        const body = payload();
        if (!body) { s.failed = null; return; }
        try {
            const { data } = await window.axios[method](url, body, { timeout: TIMEOUT });
            if (typeof data !== 'object') throw new Error('not our answer');                       // a page, after a redirect
            s.failed = null;
            savedAt.value = data.saved_at || new Date().toTimeString().slice(0, 5);
            saved(data, s.dirty);
        } catch (e) {
            if (again && refused?.(e.response?.data)) { await request(false); return; }
            s.failed = reason(e);
        }
    };
    s.send = () => {
        clearTimeout(timer);
        line = line.then(async () => {
            if (!s.dirty && !s.failed) return;
            s.sending = true;
            await request(true);
            s.sending = false;
        });
        return line;
    };
    s.touch = () => { if (readonly.value) return; s.dirty = true; finishNote.value = ''; clearTimeout(timer); timer = setTimeout(s.send, WAIT); };
    savers.push(s);
    return s;
}
const finishNote = ref('');                                          // why "Finish" left the visit open
const orderNote = ref('');                                           // a test that could not be taken off
const tabName = (k) => t(TABS.find(([tabKey]) => tabKey === k)[1]);
const saving = computed(() => savers.some((s) => s.dirty || s.sending));
const notSaved = computed(() => [...new Set([
    ...savers.filter((s) => s.failed).map((s) => (s.failed.kind === 'refused' ? `${tabName(s.tab)}: ${s.failed.why}` : s.failed.why)),
    ...(orderNote.value ? [`${tabName('o')}: ${orderNote.value}`] : []),
])]);
watch(readonly, (locked) => { if (!locked) savers.forEach((s) => s.failed && s.send()); });       // opened again: what was refused because it was closed

const beforeUnload = (e) => { if (savers.some((s) => s.dirty || s.sending || s.failed)) e.preventDefault(); };
window.addEventListener('beforeunload', beforeUnload);
// What was just typed is sent on the way out. What the server did not take already may be lost, so the person decides. The page opening itself again is not leaving.
const stopAsking = router.on('before', ({ detail: { visit } }) => {
    if (visit.method !== 'get' || visit.prefetch || new URL(visit.url, window.location.href).pathname === window.location.pathname) return;
    if (savers.some((s) => s.failed) && !window.confirm(t('vs_leave_unsaved'))) return false;
});
onBeforeUnmount(() => { gone = true; stopAsking?.(); window.removeEventListener('beforeunload', beforeUnload); savers.forEach((s) => (s.dirty || !(s === notesSaver && Object.keys(theirs).length)) && s.send()); });       // never over the text of somebody else that was not looked at

// notes
const NOTES = ['chief_complaint', 'examination', 'plan'];
const notes = reactive({ chief_complaint: props.visit.chief_complaint ?? '', examination: props.visit.examination ?? '', plan: props.visit.plan ?? '', follow_up_days: props.visit.follow_up_days ?? '', sick_leave_days: props.visit.sick_leave_days ?? 0 });
const noteRows = () => ({ ...notes, ...Object.fromEntries(NOTES.map((k) => [k, strip(notes[k])])), follow_up_days: notes.follow_up_days || null });
const noteList = listChanges(noteRows());
const theirs = reactive({});                                         // what somebody else wrote in the same box
let open = [];                                                       // boxes sent and not confirmed yet
let tried = {};                                                      // their texts: one of them in the box is our own, its answer was lost
const notesSaver = saver({
    tab: 'c', method: 'patch', url: `/visits/${props.visit.id}`,
    payload: () => {
        const rows = noteRows();
        open = [...new Set([...open, ...noteList.touched(rows)])];
        if (!open.length) return null;
        NOTES.forEach((k) => (tried[k] ??= []).push(rows[k]));
        return { ...rows, was: Object.fromEntries(open.map((k) => [k, noteList.accepted()[k]])) };
    },
    saved: () => { noteList.saved(); open = []; tried = {}; },
    refused: (answer) => {
        if (!answer?.theirs) return false;
        const now = Object.fromEntries(Object.entries(answer.theirs).map(([k, v]) => [k, strip(v)]));
        const others = Object.entries(now).filter(([k, v]) => !tried[k].includes(v));
        noteList.saved({ ...noteList.accepted(), ...now });
        others.forEach(([k, v]) => { theirs[k] = v || '—'; });
        return !others.length;
    },
});
watch(notes, () => notesSaver.touch(), { deep: true });
const closeTheirs = (k) => { delete theirs[k]; if (notesSaver.failed) notesSaver.touch(); };

// prescription
const rx = ref(props.prescriptions.map((r) => ({ ...r })));
const cleanDrug = (r) => ({ drug: strip(r.drug), dose: strip(r.dose), frequency: strip(r.frequency), duration: strip(r.duration) });
const isEmpty = (r) => !Object.values(cleanDrug(r)).some(Boolean);
const rxRows = () => rx.value.filter((r) => !isEmpty(r)).map(cleanDrug);         // a row with a dose and no name is sent, and refused with the reason
const rxList = listChanges(byDrug(rxRows()));
// the name is kept with its alert: the rows on the screen move, and a row may still be empty
const alertRows = (found, rows) => Object.entries(found ?? {}).map(([i, clashes]) => ({ drug: rows[i]?.drug, clashes }));
const alerts = ref(alertRows(props.alerts, props.prescriptions));
let rxSent = [];
const rxSaver = saver({
    tab: 'r', method: 'put', url: `/visits/${props.visit.id}/prescriptions`,
    payload: () => { rxSent = rxRows(); const touched = rxList.touched(byDrug(rxSent)); return touched.length ? { items: rxSent, touched } : null; },
    saved: (d, newer) => {
        const rows = (d.items ?? rxSent).map(cleanDrug);
        alerts.value = alertRows(d.alerts, rows);
        if (newer) { rxList.saved(); return; }
        if (JSON.stringify(rows) !== JSON.stringify(rxSent)) { rxSeen = JSON.stringify(rows); rx.value = [...rows, ...rx.value.filter(isEmpty)]; }
        rxList.saved(byDrug(rows));
    },
});
let rxSeen = JSON.stringify(rxRows());
watch(rx, () => { const now = JSON.stringify(rxRows()); if (now !== rxSeen) { rxSeen = now; rxSaver.touch(); } }, { deep: true });
const familyName = (word) => { const key = `vs_family_${word}`; const name = t(key); return name === key ? word : name; };

// services
const lines = ref(props.services.map((l) => ({ ...l })));
const quantities = (rows) => Object.fromEntries(rows.map((l) => [l.service_id, l.quantity]));
const svcList = listChanges(quantities(lines.value));
const takeLines = (rows) => { lines.value = rows; svcList.saved(quantities(rows)); };
const svcSaver = saver({
    tab: 'b', method: 'put', url: `/visits/${props.visit.id}/services`,
    payload: () => { const touched = svcList.touched(quantities(lines.value)); return touched.length ? { items: lines.value.map((l) => ({ service_id: l.service_id, quantity: l.quantity })), touched } : null; },
    saved: (d, newer) => { if (newer || !d.services) svcList.saved(); else takeLines(d.services); },
});
const total = computed(() => lines.value.reduce((s, l) => s + l.quantity * l.unit_price, 0));
const addService = ref('');
const pushService = () => {
    const s = props.catalog.find((c) => c.id === Number(addService.value));
    if (!s) return;
    const existing = lines.value.find((l) => l.service_id === s.id);
    if (existing) existing.quantity += 1; else lines.value.push({ service_id: s.id, name: s.name, name_ar: s.name_ar, quantity: 1, unit_price: s.price, total: s.price });
    addService.value = '';
    svcSaver.touch();
};
const dropService = (i) => { lines.value.splice(i, 1); svcSaver.touch(); };

// orders
const orderIds = ref(new Set(props.orders.map((o) => o.service_id)));
const orderRows = ref(props.orders.map((o) => ({ ...o })));                       // how far each ordered test has got (lab / radiology)
const orderInfo = computed(() => Object.fromEntries(orderRows.value.map((o) => [o.service_id, o])));
const ticks = (ids) => Object.fromEntries([...ids].map((id) => [id, true]));
const orderList = listChanges(ticks(orderIds.value));
// a test is put on the bill by itself, so the bill lines (and the progress of each test) come back with the answer
const orderSaver = saver({
    tab: 'o', method: 'put', url: `/visits/${props.visit.id}/orders`,
    payload: () => { const touched = orderList.touched(ticks(orderIds.value)); return touched.length ? { service_ids: [...orderIds.value], touched } : null; },
    saved: (d, newer) => {
        if (d.orders) orderRows.value = d.orders;
        if (newer || !d.orders) orderList.saved(); else { orderIds.value = new Set(d.orders.map((o) => o.service_id)); orderList.saved(ticks(orderIds.value)); }
        if (d.services && !svcSaver.dirty && !svcSaver.failed) takeLines(d.services);
    },
    // the lab started one of the tests taken off: the ticks that were removed go back, what was added stays and is sent again
    refused: (answer) => {
        const back = Object.keys(orderList.accepted()).map(Number).filter((id) => !orderIds.value.has(id));
        if (!answer?.errors?.service_ids || !back.length) return false;
        orderIds.value = new Set([...orderIds.value, ...back]);
        orderNote.value = [answer.errors.service_ids].flat()[0];
        return true;
    },
});
const toggleOrder = (id) => {
    if (readonly.value) return;
    if (orderIds.value.has(id) && orderInfo.value[id]?.locked) return;           // the lab already started it: it cannot be taken back from here
    orderNote.value = '';
    const s = new Set(orderIds.value); s.has(id) ? s.delete(id) : s.add(id); orderIds.value = s; orderSaver.touch();
};
const inCat = (cat) => props.catalog.filter((c) => c.category === cat);

// ── diagnosis, written by the doctor ─────────────────────────────────
const dxText = ref(''); const dxCode = ref(''); const dxHits = ref([]); const dxOpen = ref(false); const dxNote = ref('');
let dxTimer;
const dxSearch = () => {
    dxNote.value = '';
    clearTimeout(dxTimer);
    dxTimer = setTimeout(async () => {
        try { const { data } = await window.axios.get('/diagnoses/search', { params: { q: dxText.value } }); dxHits.value = data.diagnoses; } catch (e) { dxHits.value = []; }
    }, 200);
};
const addDx = (name, code = '') => {
    if (readonly.value) return;
    dxNote.value = strip(name) ? '' : t('vs_dx_empty');
    if (dxNote.value) return;
    router.post(`/visits/${props.visit.id}/diagnoses`, { name, code }, { preserveScroll: true, preserveState: true, only: ['diagnoses'], onSuccess: () => { dxText.value = ''; dxCode.value = ''; dxHits.value = []; dxOpen.value = false; } });
};
const removeDx = (d) => router.delete(`/visits/${props.visit.id}/diagnoses/${d.id}`, { preserveScroll: true, preserveState: true, only: ['diagnoses'] });

// ── drugs: what the doctors wrote before is offered ──────────────────
const drugText = ref(''); const drugHits = ref([]); const drugNote = ref('');
let drugTimer;
const drugSearch = () => {
    drugNote.value = '';
    clearTimeout(drugTimer);
    drugTimer = setTimeout(async () => {
        try { const { data } = await window.axios.get('/drugs/search', { params: { q: drugText.value } }); drugHits.value = data.drugs; } catch (e) { drugHits.value = []; }
    }, 200);
};
const addDrug = (name) => { const n = strip(name ?? drugText.value); if (readonly.value) return; drugNote.value = n ? '' : t('vs_rx_drug_first'); if (!n) return; rx.value.push({ drug: n, dose: '', frequency: '', duration: '' }); drugText.value = ''; drugHits.value = []; };
const dropDrug = (i) => rx.value.splice(i, 1);

// ── vitals ───────────────────────────────────────────────────────────
const editingVitals = ref(false);
const measured = () => Object.fromEntries(['bp_systolic', 'bp_diastolic', 'pulse', 'temperature', 'spo2', 'weight', 'height'].map((k) => [k, props.vitals?.[k] ?? '']));
const vf = useForm(measured());
let vitalList = listChanges(measured());
const startVitals = () => { Object.assign(vf, measured()); vf.clearErrors(); vitalList = listChanges(measured()); editingVitals.value = true; };       // as they are now: they may have been recorded since the page opened
const saveVitals = () => vf.transform((d) => ({ ...d, was: Object.fromEntries(vitalList.touched(Object.fromEntries(Object.keys(measured()).map((k) => [k, d[k]]))).map((k) => [k, vitalList.accepted()[k]])) }))
    .post(`/visits/${props.visit.id}/vitals`, { preserveScroll: true, preserveState: true, only: ['vitals'], onSuccess: () => (editingVitals.value = false) });
const stats = computed(() => {
    const v = props.vitals;
    const f = v?.flags ?? {};
    return [
        ['vs_bp', v?.bp_systolic ? `${v.bp_systolic}/${v.bp_diastolic}` : '—', 'mmHg', f.bp],
        ['vs_pulse', v?.pulse ?? '—', t('vs_unit_bpm'), f.pulse],
        ['vs_temp', v?.temperature ?? '—', '°C', f.temperature],
        ['vs_spo2', v?.spo2 ?? '—', '%', f.spo2],
        ['vs_weight', v?.weight ?? '—', 'kg', null],
        ['vs_bmi', v?.bmi ?? '—', '', f.bmi],
    ];
});

// ── finishing, reopening, printing ───────────────────────────────────
const finishing = ref(false);
const finish = async () => {
    if (finishing.value) return;
    finishing.value = true;
    finishNote.value = '';
    const known = orderNote.value;
    try {
        if (notesSaver.failed && Object.keys(theirs).length && tab.value !== 'c') {         // text of somebody else that he has not seen: shown first, written over only by the next press
            openTab('c');
            finishNote.value = t('vs_finish_not_saved', { tab: tabName('c') });
            return;
        }
        await Promise.all(savers.map((s) => s.send()));
        if (gone) return;
        const bad = savers.filter((s) => s.failed && s.failed.kind !== 'closed');                  // closed elsewhere: the server says so, with the way to open it again
        const stop = bad.find((s) => s.failed.kind === 'refused') ?? bad[0] ?? (orderNote.value !== known ? orderSaver : null);
        if (stop) {
            const kind = stop.failed?.kind;
            if (kind !== 'lost' && kind !== 'out') openTab(stop.tab);
            finishNote.value = kind === 'lost' ? t('vs_finish_no_answer') : kind === 'out' ? t('vs_finish_signed_out') : t('vs_finish_not_saved', { tab: tabName(stop.tab) });
            return;
        }
        await new Promise((done) => router.post(`/visits/${props.visit.id}/finish`, {}, { onFinish: done }));
    } finally {
        finishing.value = false;
        if (finishNote.value) { await nextTick(); document.querySelector('[data-finish-note]')?.scrollIntoView?.({ block: 'center' }); }       // on a phone it is under the bottom bar
    }
};
const reopen = () => router.post(`/visits/${props.visit.id}/reopen`, {}, { preserveScroll: true });
const preview = ref(false);
const printRx = () => { window.axios.post(`/visits/${props.visit.id}/prescription/printed`).catch(() => {}); window.print(); };
const today = computed(() => props.visit.date);
const page = usePage();
const finishError = computed(() => page.props?.errors?.visit);
</script>

<template>
    <Head :title="`${t('vs_title')} — ${pn(patient)}`" />

    <div class="pbanner" style="position:sticky;top:calc(var(--topH, 64px) + 8px);z-index:5;backdrop-filter:blur(8px)">
        <span class="av" :style="{ background: COLORS[patient.id % 8] }">{{ initials }}</span>
        <div>
            <div style="font-size:18px;font-weight:700"><bdi>{{ pn(patient) }}</bdi>{{ ' ' }}
                <span class="mute small b"><template v-if="ageText(t, patient)">{{ ageText(t, patient) }} · </template>{{ patient.gender === 'M' ? t('pt_male') : t('pt_female') }} · <span dir="ltr">{{ patient.code }}</span></span></div>
            <div class="chips">
                <span v-if="patient.allergies" class="bd bad">{{ t('pt_allergy_badge', { a: patient.allergies }) }}</span>
                <span v-else-if="patient.no_known_allergies" class="bd ok">{{ t('pt_no_allergy') }}</span>
                <span v-else class="bd warn">{{ t('pt_allergy_not_asked') }}</span>
                <span v-if="patient.chronic_conditions" class="bd warn">{{ patient.chronic_conditions }}</span>
                <span v-if="features.insurance" class="bd nodot" :class="{ cash: 'mute', insurance: 'info', corporate: 'vio' }[patient.payer_type]">{{ t('pt_pay_' + patient.payer_type) }}<template v-if="patient.insurer_name"> · {{ nm(patient, 'insurer_name') }}</template></span>
            </div>
        </div>
        <div class="meta">
            <div>{{ t('vs_doctor') }}<b>{{ visit.doctor.name }}</b></div>
            <div>{{ t('vs_visit') }}<b><span class="bd nodot" :class="finished ? 'ok' : 'vio'">{{ finished ? t('vs_status_finished') : t('vs_status_open') }}</span></b></div>
        </div>
    </div>

    <div class="split" :inert="finishing || null">
        <div style="min-width:0">
            <div v-if="!can_edit" class="note" role="status" data-other-branch><Icon name="lock" size="sm" /><span>{{ t('vs_read_only_branch', { branch: nm(clinic.branch ?? {}) }) }}</span></div>
            <div v-else-if="finished" class="note" role="status"><Icon name="lock" size="sm" /><span>{{ t('vs_finished_note') }}</span>
                <button type="button" class="btn line sm" style="margin-inline-start:auto" @click="reopen">{{ t('vs_reopen') }}</button></div>

            <div class="tabs"><button v-for="[k, key] in TABS" :key="k" type="button" :class="{ on: tab === k }" @click="openTab(k)">{{ t(key) }}</button></div>
            <div class="xs mute" style="text-align:end;min-height:16px;margin-bottom:6px" role="status">
                <div v-for="why in notSaved" :key="why" class="neg">{{ t('vs_not_saved') }} {{ why }}</div>
                <template v-if="saving">{{ t('vs_saving') }}</template><template v-else-if="savedAt && !savers.some((s) => s.failed)">{{ t('vs_saved', { time: savedAt }) }}</template>
            </div>

            <!-- Consultation -->
            <Card v-if="tab === 'c'" :title="t('vs_notes')" acc="blue">
                <div class="form">
                    <div class="fld full"><label>{{ t('vs_complaint') }}</label><textarea v-model="notes.chief_complaint" class="inp" :disabled="readonly"></textarea>
                        <div v-if="theirs.chief_complaint" class="note" role="status" data-theirs="chief_complaint"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('vs_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.chief_complaint }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="closeTheirs('chief_complaint')"><Icon name="x" size="sm" /></button></div>
                    </div>
                    <div class="fld full"><label>{{ t('vs_exam') }}</label><textarea v-model="notes.examination" class="inp" :disabled="readonly"></textarea>
                        <div v-if="theirs.examination" class="note" role="status" data-theirs="examination"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('vs_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.examination }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="closeTheirs('examination')"><Icon name="x" size="sm" /></button></div>
                    </div>

                    <div class="fld full"><label>{{ t('vs_dx') }}</label>
                        <div class="chips">
                            <span v-for="d in diagnoses" :key="d.id" class="chip on">{{ d.name }}<span v-if="d.code" dir="ltr" class="xs"> ({{ d.code }})</span>
                                <button v-if="!readonly" type="button" class="chipx" :aria-label="t('vs_remove')" @click="removeDx(d)"><Icon name="x" size="sm" /></button></span>
                        </div>
                        <div v-if="!readonly" class="dxbox">
                            <div class="row wrap" style="gap:8px">
                                <div class="sch" style="flex:1 1 220px"><input v-model="dxText" class="inp" :placeholder="t('vs_dx_ph')" :aria-label="t('vs_dx_ph')" autocomplete="off" @input="dxOpen = true; dxSearch()" @focus="dxOpen = true; dxSearch()" @keydown.enter.prevent="addDx(dxText, dxCode)"></div>
                                <input v-model="dxCode" class="inp" style="max-width:130px" dir="ltr" :placeholder="t('vs_dx_code')" :aria-label="t('vs_dx_code')" maxlength="20" @keydown.enter.prevent="addDx(dxText, dxCode)">
                                <button type="button" class="btn soft sm" @click="addDx(dxText, dxCode)"><Icon name="plus" size="sm" />{{ t('vs_dx_add') }}</button>
                            </div>
                            <div v-if="dxNote" class="err">{{ dxNote }}</div><FieldError v-else of="name" /><FieldError of="code" />
                            <ul v-if="dxOpen && dxHits.length" class="ptresults" style="position:static;margin-top:6px">
                                <li v-for="h in dxHits" :key="h.id"><button type="button" @click="addDx(h.name, h.code ?? '')">{{ h.name }}<span v-if="h.code" class="mute" dir="ltr"> · {{ h.code }}</span></button></li>
                            </ul>
                            <div class="hint" style="margin-top:6px">{{ t('vs_dx_hint') }}</div>
                        </div>
                    </div>

                    <div class="fld full"><label>{{ t('vs_plan') }}</label><textarea v-model="notes.plan" class="inp" :disabled="readonly"></textarea>
                        <div v-if="theirs.plan" class="note" role="status" data-theirs="plan"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('vs_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.plan }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="closeTheirs('plan')"><Icon name="x" size="sm" /></button></div>
                    </div>
                    <div class="fld"><label>{{ t('vs_followup') }}</label>
                        <select v-model="notes.follow_up_days" class="inp" :disabled="readonly"><option value="">{{ t('vs_followup_none') }}</option><option v-for="n in follow_up_choices" :key="n" :value="n">{{ t('vs_follow_n', { n }) }}</option></select></div>
                    <div class="fld"><label>{{ t('vs_sick') }}</label>
                        <select v-model="notes.sick_leave_days" class="inp" :disabled="readonly"><option :value="0">{{ t('vs_sick_none') }}</option><option v-for="n in sick_leave_choices.filter((x) => x > 0)" :key="n" :value="n">{{ n === 1 ? t('vs_sick_one') : t('vs_sick_n', { n }) }}</option></select></div>
                </div>
            </Card>

            <!-- Orders -->
            <div v-if="tab === 'o'" class="grid g2">
                <Card v-if="features.lab" :title="t('vs_orders_lab')" acc="teal">
                    <div class="col" style="gap:6px">
                        <div v-for="s in inCat('lab')" :key="s.id" class="row" style="gap:8px">
                            <button type="button" class="row ordrow" style="flex:1" @click="toggleOrder(s.id)"><span class="cb" :class="{ on: orderIds.has(s.id) }"></span><span>{{ nm(s) }}</span><span class="sp"></span><span class="mute small" dir="ltr">{{ money(s.price) }}</span></button>
                            <component :is="orderInfo[s.id].can_open ? Link : 'span'" v-if="orderIds.has(s.id) && orderInfo[s.id]?.status" :href="orderInfo[s.id].can_open ? `/investigations/${orderInfo[s.id].investigation_id}` : undefined" class="bd nodot" :class="orderInfo[s.id].status === 'released' || orderInfo[s.id].status === 'reported' ? 'ok' : 'warn'" :title="orderInfo[s.id].locked ? t('lx_visit_locked') : ''" data-order-status>{{ t('lx_st_' + orderInfo[s.id].status) }}</component>
                        </div>
                        <span v-if="!inCat('lab').length" class="mute small">{{ t('sv_none') }}</span>
                    </div>
                </Card>
                <Card v-if="features.radiology" :title="t('vs_orders_rad')" acc="violet">
                    <div class="col" style="gap:6px">
                        <div v-for="s in inCat('rad')" :key="s.id" class="row" style="gap:8px">
                            <button type="button" class="row ordrow" style="flex:1" @click="toggleOrder(s.id)"><span class="cb" :class="{ on: orderIds.has(s.id) }"></span><span>{{ nm(s) }}</span><span class="sp"></span><span class="mute small" dir="ltr">{{ money(s.price) }}</span></button>
                            <component :is="orderInfo[s.id].can_open ? Link : 'span'" v-if="orderIds.has(s.id) && orderInfo[s.id]?.status" :href="orderInfo[s.id].can_open ? `/investigations/${orderInfo[s.id].investigation_id}` : undefined" class="bd nodot" :class="orderInfo[s.id].status === 'released' || orderInfo[s.id].status === 'reported' ? 'ok' : 'warn'" :title="orderInfo[s.id].locked ? t('lx_visit_locked') : ''" data-order-status>{{ t('lx_st_' + orderInfo[s.id].status) }}</component>
                        </div>
                        <span v-if="!inCat('rad').length" class="mute small">{{ t('sv_none') }}</span>
                    </div>
                </Card>
                <div v-if="!features.lab && !features.radiology" class="note info" style="grid-column:1/-1"><Icon name="info" size="sm" /><span>{{ t('vs_orders_none') }}</span></div>
                <div v-else class="hint" style="grid-column:1/-1">{{ t('vs_orders_later') }} {{ t('lx_visit_billed') }}</div>
            </div>

            <!-- Prescription -->
            <Card v-if="tab === 'r'" :title="t('vs_rx')" acc="green">
                <template #acts><button type="button" class="btn line sm" @click="preview = true"><Icon name="print" size="sm" />{{ t('vs_rx_print') }}</button></template>
                <div v-for="(a, i) in alerts" :key="i" class="note bad" role="alert">
                    <Icon name="alert" size="sm" />
                    <div><b>{{ t('vs_alert') }}</b> — <b dir="auto">{{ a.drug }}</b>
                        <div v-for="c in a.clashes" :key="c.type + c.word">{{ c.type === 'family' ? t('vs_alert_family', { family: familyName(c.word) }) : t('vs_alert_word', { word: c.word }) }}</div>
                        <div class="small" style="margin-top:2px">{{ t('vs_alert_note') }}</div></div>
                </div>

                <div v-if="rx.length" class="rx small faint"><span>{{ t('vs_rx_drug') }}</span><span>{{ t('vs_rx_dose') }}</span><span>{{ t('vs_rx_freq') }}</span><span>{{ t('vs_rx_dur') }}</span><span></span></div>
                <div v-for="(r, i) in rx" :key="i" class="rx">
                    <input v-model="r.drug" class="inp sm b" dir="auto" :disabled="readonly" :aria-label="t('vs_rx_drug')">
                    <input v-model="r.dose" class="inp sm" dir="auto" :disabled="readonly" :aria-label="t('vs_rx_dose')">
                    <input v-model="r.frequency" class="inp sm" dir="auto" :disabled="readonly" :aria-label="t('vs_rx_freq')">
                    <input v-model="r.duration" class="inp sm" dir="auto" :disabled="readonly" :aria-label="t('vs_rx_dur')">
                    <button v-if="!readonly" type="button" class="ib" :aria-label="t('vs_remove')" @click="dropDrug(i)"><Icon name="trash" size="sm" /></button><span v-else></span>
                </div>
                <div v-if="!rx.length" class="small mute">{{ t('vs_rx_empty') }}</div>

                <div v-if="!readonly" class="dxbox mt">
                    <div class="row" style="gap:8px"><input v-model="drugText" class="inp sm" :placeholder="t('vs_rx_ph')" :aria-label="t('vs_rx_ph')" autocomplete="off" @input="drugSearch" @keydown.enter.prevent="addDrug()"><button type="button" class="btn soft sm" @click="addDrug()"><Icon name="plus" size="sm" />{{ t('vs_rx_add') }}</button></div>
                    <div v-if="drugNote" class="err">{{ drugNote }}</div>
                    <ul v-if="drugHits.length" class="ptresults" style="position:static;margin-top:6px"><li v-for="h in drugHits" :key="h"><button type="button" @click="addDrug(h)">{{ h }}</button></li></ul>
                    <div class="hint" style="margin-top:6px">{{ t('vs_rx_hint') }}</div>
                </div>
            </Card>

            <!-- Services & billing -->
            <Card v-if="tab === 'b'" :title="t('vs_svc')" acc="amber">
                <div class="tw" style="border:0;box-shadow:none">
                    <table class="tbl dense">
                        <thead><tr><th>{{ t('vs_svc_service') }}</th><th class="num">{{ t('vs_svc_qty') }}</th><th class="num">{{ t('vs_svc_price') }}</th><th class="num">{{ t('vs_svc_total') }}</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="(l, i) in lines" :key="i">
                                <td>{{ nm(l) }}</td>
                                <td class="num"><input v-model.number="l.quantity" class="inp sm qty" :aria-label="t('vs_svc_qty')" type="number" min="1" max="99" :disabled="readonly" @input="svcSaver.touch()"></td>
                                <td class="num" dir="ltr">{{ money(l.unit_price) }}</td>
                                <td class="num" dir="ltr"><b>{{ money(l.quantity * l.unit_price) }}</b></td>
                                <td class="num"><button v-if="!readonly" type="button" class="ib" :aria-label="t('vs_remove')" @click="dropService(i)"><Icon name="trash" size="sm" /></button></td>
                            </tr>
                            <tr v-if="!lines.length"><td colspan="5" class="mute" style="text-align:center;padding:18px">{{ t('vs_svc_none') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="!readonly" class="row mt" style="gap:8px">
                    <select v-model="addService" class="inp sm" :aria-label="t('vs_svc_add')"><option value="">{{ t('vs_svc_add') }}…</option><option v-for="c in catalog" :key="c.id" :value="c.id">{{ nm(c) }} — {{ money(c.price) }}</option></select>
                    <button type="button" class="btn soft sm" :disabled="!addService" @click="pushService"><Icon name="plus" size="sm" />{{ t('vs_add') }}</button>
                </div>
                <div class="row mt"><span class="b">{{ t('vs_svc_total') }}</span><span class="sp"></span><span class="b" style="font-size:18px" dir="ltr">{{ money(total) }} {{ currency }}</span></div>
                <div class="small mute mt2">{{ t('vs_svc_bill_note') }}</div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('vs_vitals')" acc="teal" :sub="vitals && vitals.by ? t('vs_vitals_by', { name: vitals.by, time: vitals.at }) : ''">
                <template v-if="!editingVitals">
                    <div v-if="vitals" class="grid g2" style="gap:10px">
                        <div v-for="[k, v, u, flag] in stats" :key="k" class="stat vstat" :class="flag">
                            <span class="l">{{ t(k) }}</span>
                            <span class="v" style="font-size:19px"><span dir="ltr">{{ v }}</span> <small class="mute" style="font-size:11px">{{ u }}</small></span>
                        </div>
                    </div>
                    <div v-else class="small mute">{{ t('vs_vitals_none') }}</div>
                    <button v-if="!readonly" type="button" class="btn line sm mt" style="width:100%" @click="startVitals">{{ t('vs_vitals_edit') }}</button>
                    <div v-if="vitals" class="hint" style="margin-top:8px">{{ t('vs_vitals_hint') }}</div>
                </template>
                <form v-else class="form" style="grid-template-columns:1fr 1fr" @submit.prevent="saveVitals" novalidate>
                    <div class="fld"><label>{{ t('vs_bp') }} ↑</label><input v-model="vf.bp_systolic" class="inp sm" type="number" inputmode="numeric" dir="ltr" placeholder="120"></div>
                    <div class="fld"><label>{{ t('vs_bp') }} ↓</label><input v-model="vf.bp_diastolic" class="inp sm" type="number" inputmode="numeric" dir="ltr" placeholder="80"></div>
                    <div class="fld"><label>{{ t('vs_pulse') }}</label><input v-model="vf.pulse" class="inp sm" type="number" inputmode="numeric" dir="ltr"><FieldError of="pulse" /></div>
                    <div class="fld"><label>{{ t('vs_temp') }} °C</label><input v-model="vf.temperature" class="inp sm" type="number" step="0.1" inputmode="decimal" dir="ltr"><FieldError of="temperature" /></div>
                    <div class="fld"><label>{{ t('vs_spo2') }} %</label><input v-model="vf.spo2" class="inp sm" type="number" inputmode="numeric" dir="ltr"><FieldError of="spo2" /></div>
                    <div class="fld"><label>{{ t('vs_weight') }} kg</label><input v-model="vf.weight" class="inp sm" type="number" step="0.1" inputmode="decimal" dir="ltr"><FieldError of="weight" /></div>
                    <div class="fld"><label>{{ t('vs_height') }} cm</label><input v-model="vf.height" class="inp sm" type="number" inputmode="numeric" dir="ltr"><FieldError of="height" /></div>
                    <div class="full err" v-if="vf.errors.bp_systolic || vf.errors.bp_diastolic">{{ vf.errors.bp_systolic || vf.errors.bp_diastolic }}</div>
                    <div class="full row" style="gap:8px"><button class="btn sm" type="submit" :disabled="vf.processing">{{ t('vs_vitals_save') }}</button><button class="btn line sm" type="button" @click="editingVitals = false">{{ t('cancel') }}</button></div>
                </form>
            </Card>

            <Card :title="t('vs_last')" acc="violet">
                <div v-if="previous" class="small"><b dir="ltr">{{ previous.date }}</b> — <template v-if="previous.diagnoses.length">{{ previous.diagnoses.join('، ') }}</template><template v-else>{{ previous.complaint }}</template></div>
                <div v-else class="small mute">{{ t('vs_last_none') }}</div>
            </Card>

            <button v-if="!readonly" type="button" class="btn green" style="height:46px" :disabled="finishing" @click="finish"><Icon name="check" size="sm" />{{ t('vs_finish') }}</button>
            <div v-if="finishNote || finishError" class="err" role="alert" data-finish-note>{{ finishNote || finishError }}</div>
            <Link v-if="readonly" href="/queue" class="btn line">{{ t('vs_back') }}</Link>
        </div>
    </div>

    <!-- the prescription on paper -->
    <Modal v-if="preview" @close="preview = false">
        <div class="mdl w">
            <div class="mh"><h3>{{ t('vs_rx_preview') }}</h3><span class="sp"></span><button class="ib no-print" type="button" :aria-label="t('close')" @click="preview = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="paper">
                    <div class="hd">
                        <div><b style="font-size:18px">{{ tt(clinic.name, clinic.name_ar) }}</b><div v-if="clinic.branch" class="small">{{ nm(clinic.branch) }}</div></div>
                        <div style="text-align:end;font-size:12px"><b>{{ visit.doctor.name }}</b><br>{{ tt(visit.doctor.specialty, visit.doctor.specialty_ar) }}</div>
                    </div>
                    <div class="small" style="margin-top:14px">{{ t('pt_col_patient') }}: <b>{{ pn(patient) }}</b> · <span dir="ltr">{{ patient.code }}</span> · <span dir="ltr">{{ today }}</span></div>
                    <div v-if="patient.allergies" class="small" style="margin-top:4px"><b>{{ t('pt_card_allergies') }}:</b> {{ patient.allergies }}</div>
                    <div class="tw-paper"><table class="mt">
                        <thead><tr><th>{{ t('vs_rx_drug') }}</th><th>{{ t('vs_rx_dose') }}</th><th>{{ t('vs_rx_freq') }}</th><th>{{ t('vs_rx_dur') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in rx.filter((x) => x.drug.trim())" :key="i"><td><b>{{ r.drug }}</b></td><td>{{ r.dose }}</td><td>{{ r.frequency }}</td><td>{{ r.duration }}</td></tr>
                            <tr v-if="!rx.some((x) => x.drug.trim())"><td colspan="4" class="mute">{{ t('vs_rx_empty') }}</td></tr>
                        </tbody>
                    </table></div>
                    <div v-if="notes.follow_up_days" class="small" style="margin-top:14px">{{ t('vs_followup') }}: <b>{{ t('vs_follow_n', { n: notes.follow_up_days }) }}</b></div>
                </div>
            </div>
            <div class="mf no-print"><button class="btn line" type="button" @click="preview = false">{{ t('close') }}</button><button class="btn" type="button" @click="printRx"><Icon name="print" size="sm" />{{ t('vs_rx_print_btn') }}</button></div>
        </div>
    </Modal>
</template>
