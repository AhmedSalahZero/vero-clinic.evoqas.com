<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import LineChart from '@/Components/LineChart.vue';
import CreditSources from '@/Components/CreditSources.vue';
import { useT } from '@/composables/useT';
import { ageText } from '@/lib/age';
import { money, today } from '@/lib/format';

const props = defineProps({
    patient: Object, tabs: Array, tab: String, can_clinical: Boolean, documents: Array,
    payers: { type: Array, default: () => [] }, can_change_payer: { type: Boolean, default: false }, insurance_on: { type: Boolean, default: false },
    insurers: { type: Array, default: () => [] },
    tests: { type: Array, default: () => [] },
    upcoming: { type: Array, default: () => [] }, can_book: { type: Boolean, default: false },
    summary: { type: Object, default: () => ({ visits: 0, last_visit: null }) }, history: { type: Object, default: null },
    invoices: { type: Array, default: () => [] }, can_invoices: { type: Boolean, default: false }, credit: { type: Object, default: null }, packages: { type: Array, default: () => [] },
    show_due: { type: Boolean, default: false },   // somebody who works in one branch: records of the others carry `elsewhere`, the name of their branch
});
const { t, pn, nm } = useT();

const cur = ref(props.tab);
const setTab = (k) => { cur.value = k; window.history.replaceState({}, '', `/patients/${props.patient.id}?tab=${k}`); };

const COLORS = ['var(--c1)', 'var(--c2)', 'var(--c3)', 'var(--c4)', 'var(--c5)', 'var(--c6)', 'var(--c7)', 'var(--c8)'];
const initials = computed(() => pn(props.patient).replace(/^(Dr\.|د\.)\s*/, '').split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase());
const payerBadge = computed(() => ({ cash: 'mute', insurance: 'info', corporate: 'vio' }[props.patient.payer_type] ?? 'mute'));

const kb = (n) => (n >= 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
const fileIcon = (d) => (/pdf|word/.test(d.mime || '') ? 'clip' : /image/.test(d.mime || '') ? 'scan' : 'clip');
const fileColor = (i) => ['blue', 'teal', 'violet', 'green'][i % 4];

// ── change payer ──
const payerOpen = ref(false);
const pf = useForm({ payer_type: 'cash', insurer_id: '', member_number: '', card_expiry: '', starts_on: '', note: '', correction: false });
const startChange = () => {
    const cur = props.payers.find((x) => x.current) ?? {};
    Object.assign(pf, { payer_type: cur.payer_type ?? 'cash', insurer_id: cur.insurer_id ?? '', member_number: cur.member_number ?? '', card_expiry: cur.card_expiry ?? '', starts_on: today(), note: '', correction: false });
    pf.clearErrors();
    payerOpen.value = true;
};
const choosePayer = (k) => { if (k !== pf.payer_type) pf.insurer_id = ''; pf.payer_type = k; };
const payersOf = computed(() => props.insurers.filter((i) => i.type === pf.payer_type));       // insurance companies or corporate clients, never both
const savePayer = () => pf.post(`/patients/${props.patient.id}/payer`, { preserveScroll: true, onSuccess: () => (payerOpen.value = false) });
const badgeOf = (k) => ({ cash: 'mute', insurance: 'info', corporate: 'vio' }[k] ?? 'mute');

// ── the patient's credit: advances paid ahead ──
const METHODS = ['cash', 'card', 'wallet', 'transfer'];
const adv = ref(false);
const af = useForm({ method: 'cash', amount: '', currency: '', exchange_rate: '', reference: '' });
const startAdvance = () => { Object.assign(af, { method: 'cash', amount: '', currency: props.credit.currencies.main, exchange_rate: '', reference: '' }); af.clearErrors(); adv.value = true; };
const chooseAdvCurrency = (c) => { af.currency = c; af.amount = ''; af.exchange_rate = c === props.credit.currencies.main ? '' : (props.credit.currencies.rates?.[c] ?? ''); };
const submitAdvance = () => af.post(`/patients/${props.patient.id}/advances`, { preserveScroll: true, onSuccess: () => (adv.value = false) });
const rfd = ref(false);
const rf = useForm({ method: 'cash', amount: '', reference: '' });
const startRefund = () => { Object.assign(rf, { method: 'cash', amount: props.credit.balance, reference: '' }); rf.clearErrors(); rfd.value = true; };
const submitRefund = () => rf.post(`/patients/${props.patient.id}/credit-refunds`, { preserveScroll: true, onSuccess: () => (rfd.value = false) });

const picker = ref(null);
const upload = (e) => {
    const file = e.target.files[0];
    if (!file) return;
    router.post(`/patients/${props.patient.id}/documents`, { file }, { forceFormData: true, preserveScroll: true });
    e.target.value = '';
};
const remove = (d) => window.confirm(t('pt_doc_confirm', { name: d.name })) && router.delete(`/patients/${props.patient.id}/documents/${d.id}`, { preserveScroll: true });
</script>

<template>
    <Head :title="pn(patient)" />

    <div class="pbanner">
        <span class="av l" :style="{ background: COLORS[patient.id % 8] }">{{ initials }}</span>
        <div>
            <div style="font-size:22px;font-weight:700">{{ pn(patient) }}</div>
            <div class="mute">
                <template v-if="ageText(t, patient)">{{ ageText(t, patient) }} · </template>{{ patient.gender === 'M' ? t('pt_male') : t('pt_female') }}
                · <span dir="ltr">{{ patient.code }}</span> · <span dir="ltr">{{ patient.phone }}</span>
            </div>
            <div class="chips mt2">
                <span class="bd nodot" :class="payerBadge">{{ t('pt_pay_' + patient.payer_type) }}<template v-if="patient.insurer_name"> · {{ nm(patient, 'insurer_name') }}</template></span>
                <template v-if="can_clinical">
                    <span v-if="patient.allergies" class="bd bad">{{ t('pt_allergy_badge', { a: patient.allergies }) }}</span>
                    <span v-else-if="patient.no_known_allergies" class="bd ok">{{ t('pt_no_allergy') }}</span>
                    <span v-else class="bd warn">{{ t('pt_allergy_not_asked') }}</span>
                    <span v-if="patient.chronic_conditions" class="bd warn">{{ patient.chronic_conditions }}</span>
                    <span v-if="patient.blood_group" class="bd mute nodot" dir="ltr">{{ patient.blood_group }}</span>
                </template>
            </div>
        </div>
        <div class="meta">
            <div>{{ t('pt_visits') }}<b>{{ summary.visits }}</b></div>
            <div>{{ t('pt_last_visit') }}<b dir="ltr">{{ summary.last_visit ?? '—' }}</b></div>
        </div>
    </div>

    <div class="row wrap mb">
        <Link v-if="can_book" :href="`/appointments?patient=${patient.id}`" class="btn"><Icon name="plus" size="sm" />{{ t('ap_book') }}</Link>
        <Link :href="`/patients/${patient.id}/edit`" class="btn line"><Icon name="edit" size="sm" />{{ t('edit') }}</Link>
    </div>

    <div class="tabs">
        <button v-for="k in tabs" :key="k" type="button" :class="{ on: cur === k }" @click="setTab(k)">{{ t('pt_tab_' + k) }}</button>
    </div>

    <!-- Overview -->
    <div v-if="cur === 'ov'" class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card v-if="can_clinical" :title="t('pt_card_recent')" acc="teal">
                <div v-for="v in (history?.visits ?? []).slice(0, 3)" :key="v.id" class="visitrow">
                    <Link :href="`/visits/${v.id}`" class="b" dir="ltr">{{ v.date }}</Link>
                    <span class="mute small"> · {{ v.doctor }}</span><span v-if="v.elsewhere" class="bd mute nodot" data-elsewhere style="margin-inline-start:6px">{{ nm(v.elsewhere) }}</span>
                    <div class="chips" style="margin-top:4px"><span v-for="d in v.diagnoses" :key="d" class="chip on">{{ d }}</span><span v-if="!v.diagnoses.length" class="small mute">{{ v.complaint }}</span></div>
                </div>
                <div v-if="!(history?.visits ?? []).length" class="empty">{{ t('pt_empty_visits') }}</div>
            </Card>
            <Card v-if="can_clinical" :title="t('pt_bp_trend')" acc="red">
                <LineChart v-if="(history?.bp_trend ?? []).length" :points="history.bp_trend.map((p) => ({ date: p.date, a: p.sys, b: p.dia }))" :labels="[t('pt_bp_sys'), t('pt_bp_dia')]" :title="t('pt_bp_trend')" />
                <div v-else class="small mute">{{ t('pt_bp_none') }}</div>
            </Card>
            <Card :title="t('pt_card_contact')" acc="blue">
                <dl class="kv">
                    <dt>{{ t('pt_v_phone') }}</dt><dd dir="ltr">{{ patient.phone }}</dd>
                    <dt v-if="patient.email">{{ t('pt_v_email') }}</dt><dd v-if="patient.email" dir="ltr">{{ patient.email }}</dd>
                    <dt v-if="patient.national_id">{{ t('pt_v_nid') }}</dt><dd v-if="patient.national_id" dir="ltr">{{ patient.national_id }}</dd>
                    <dt v-if="patient.date_of_birth">{{ t('pt_v_dob') }}</dt><dd v-if="patient.date_of_birth" dir="ltr">{{ patient.date_of_birth }}</dd>
                    <dt v-if="patient.address">{{ t('pt_v_address') }}</dt><dd v-if="patient.address">{{ patient.address }}</dd>
                    <dt v-if="patient.emergency_contact">{{ t('pt_v_emerg') }}</dt><dd v-if="patient.emergency_contact"><bdi>{{ patient.emergency_contact }}</bdi><template v-if="patient.emergency_details"> · <bdi dir="ltr">{{ patient.emergency_details }}</bdi></template></dd>
                </dl>
            </Card>
        </div>
        <div class="col" style="gap:16px">
            <Card :title="t('pt_card_payer')" acc="green">
                <template #acts><button v-if="can_change_payer" class="btn line xs" type="button" @click="startChange"><Icon name="refresh" size="sm" />{{ t('pt_payer_change') }}</button></template>
                <dl class="kv">
                    <dt>{{ t('pt_col_payer') }}</dt><dd>{{ t('pt_pay_' + patient.payer_type) }}</dd>
                    <template v-if="patient.insurer_name"><dt>{{ t('pt_v_insurer') }}</dt><dd>{{ nm(patient, 'insurer_name') }}</dd></template>
                    <template v-if="patient.member_number"><dt>{{ t('pt_v_member') }}</dt><dd dir="ltr">{{ patient.member_number }}</dd></template>
                    <template v-if="patient.card_expiry"><dt>{{ t('pt_v_expiry') }}</dt><dd dir="ltr">{{ patient.card_expiry }}</dd></template>
                    <dt>{{ t('pt_v_registered') }}</dt><dd dir="ltr">{{ patient.registered }}</dd>
                    <template v-if="patient.branch"><dt>{{ t('pt_v_branch') }}</dt><dd>{{ nm(patient.branch) }}</dd></template>
                    <template v-if="patient.source"><dt>{{ t('pt_v_source') }}</dt><dd>{{ t('pt_src_' + patient.source) }}</dd></template>
                </dl>
            </Card>
            <Card v-if="insurance_on && payers.length" :title="t('pt_payer_history')" acc="teal">
                <div class="tl">
                    <div v-for="h in payers" :key="h.id + '-' + h.starts_on" class="ev" :style="{ '--c': h.current ? 'var(--green)' : 'var(--line2)' }">
                        <div class="d"><span dir="ltr">{{ h.starts_on }} → {{ h.ends_on ?? t('pt_payer_present') }}</span></div>
                        <div class="t"><span class="bd nodot" :class="badgeOf(h.payer_type)">{{ t('pt_pay_' + h.payer_type) }}</span>
                            <span v-if="h.current" class="bd ok nodot">{{ t('pt_payer_current') }}</span></div>
                        <div v-if="h.insurer_name" class="small mute"><bdi>{{ nm(h, 'insurer_name') }}</bdi><template v-if="h.member_number"> · <bdi dir="ltr">{{ h.member_number }}</bdi></template></div>
                        <div v-if="h.note" class="small mute">{{ h.note }}</div>
                        <div v-if="h.by" class="xs faint">{{ t('pt_payer_by') }}: {{ h.by }}</div>
                    </div>
                </div>
            </Card>
            <Card v-if="can_clinical" :title="t('lx_pt_title')" acc="teal" data-card="tests">
                <div v-for="x in tests" :key="x.id" class="row" style="padding:6px 0;gap:10px">
                    <component :is="x.can_open ? Link : 'span'" :href="x.can_open ? `/investigations/${x.id}` : undefined" class="b">{{ nm(x) }}</component><span v-if="x.elsewhere" class="bd mute nodot" data-elsewhere>{{ nm(x.elsewhere) }}</span>
                    <span class="sp"></span>
                    <span v-if="x.abnormal" class="bd bad nodot">{{ t('lx_abnormal_tag') }}</span>
                    <span class="bd nodot" :class="x.status === 'released' || x.status === 'reported' ? 'ok' : 'warn'">{{ t('lx_st_' + x.status) }}</span>
                </div>
                <div v-if="!tests.length" class="small mute">{{ t('lx_pt_none') }}</div>
            </Card>
            <Card :title="t('pt_card_upcoming')" acc="violet">
                <div v-for="u in upcoming" :key="u.id" class="row" style="padding:6px 0;gap:10px">
                    <Icon name="calendar" size="sm" />
                    <div style="flex:1;min-width:0"><div class="b"><span dir="ltr">{{ u.date }} · {{ u.time }}</span></div>
                        <div class="small mute">{{ t('ap_upcoming_with', { doctor: u.doctor }) }}<template v-if="u.service"> · {{ nm(u.service) }}</template></div></div><span v-if="u.elsewhere" class="bd mute nodot" data-elsewhere>{{ nm(u.elsewhere) }}</span>
                </div>
                <div v-if="!upcoming.length" class="small mute">{{ t('pt_empty_upcoming') }}</div>
            </Card>
            <Card v-if="can_clinical" :title="t('pt_card_meds')" acc="amber">
                <div v-for="(m, i) in (history?.medications ?? [])" :key="i" class="small" style="padding:4px 0"><b>{{ m.drug }}</b><span v-if="m.dose || m.frequency || m.duration" class="mute"> — {{ [m.dose, m.frequency, m.duration].filter(Boolean).join(' · ') }}</span></div>
                <div v-if="!(history?.medications ?? []).length" class="small mute">{{ t('pt_empty_meds') }}</div>
            </Card>
        </div>
    </div>

    <!-- Timeline -->
    <Card v-if="cur === 'tl'" :title="t('pt_tab_tl')" acc="blue">
        <div v-if="(history?.visits ?? []).length" class="tl">
            <div v-for="v in history.visits" :key="v.id" class="ev" :style="{ '--c': v.status === 'finished' ? 'var(--blue)' : 'var(--violet)' }">
                <div class="d"><span dir="ltr">{{ v.date }}</span><span v-if="v.status !== 'finished'" class="bd vio nodot" style="margin-inline-start:8px">{{ t('pt_tl_open') }}</span></div>
                <div class="t"><Link :href="`/visits/${v.id}`">{{ v.doctor }}</Link><span v-if="v.bp" class="mute small" dir="ltr"> · {{ v.bp }} mmHg</span><span v-if="v.elsewhere" class="bd mute nodot" data-elsewhere style="margin-inline-start:6px">{{ nm(v.elsewhere) }}</span></div>
                <div v-if="v.complaint" class="small">{{ v.complaint }}</div>
                <div v-if="v.diagnoses.length" class="chips" style="margin-top:4px"><span v-for="d in v.diagnoses" :key="d" class="chip on">{{ d }}</span></div>
                <div v-if="v.plan" class="small mute" style="margin-top:4px">{{ v.plan }}</div>
                <div class="xs mute" style="margin-top:4px">
                    <span v-if="v.drugs.length">{{ t('pt_tl_rx', { n: v.drugs.length }) }}: {{ v.drugs.join('، ') }}</span>
                    <span v-if="v.follow_up_days"> · {{ t('pt_tl_followup', { n: v.follow_up_days }) }}</span>
                    <span v-if="v.sick_leave_days"> · {{ t('pt_tl_sick', { n: v.sick_leave_days }) }}</span>
                </div>
            </div>
        </div>
        <div v-else class="empty">{{ t('pt_empty_timeline') }}</div>
    </Card>

    <!-- Medical history -->
    <div v-if="cur === 'mh'" class="grid g2">
        <Card :title="t('pt_card_allergies')" acc="red">
            <span v-if="patient.allergies" class="bd bad">{{ patient.allergies }}</span><span v-else-if="patient.no_known_allergies" class="bd ok">{{ t('pt_no_allergy') }}</span><span v-else class="bd warn">{{ t('pt_allergy_not_asked') }}</span>
        </Card>
        <Card :title="t('pt_card_chronic')" acc="amber">
            <span v-if="patient.chronic_conditions" class="bd warn">{{ patient.chronic_conditions }}</span><span v-else class="mute">{{ t('pt_none_recorded') }}</span>
        </Card>
        <Card :title="t('pt_card_surg')" acc="violet">
            <div v-if="patient.surgeries" class="small">{{ patient.surgeries }}</div><span v-else class="mute">{{ t('pt_none_recorded') }}</span>
        </Card>
        <Card :title="t('pt_card_family')" acc="teal">
            <div v-if="patient.family_history" class="small">{{ patient.family_history }}</div><span v-else class="mute">{{ t('pt_none_recorded') }}</span>
        </Card>
    </div>

    <!-- Invoices (arrive with billing) -->
    <Card v-if="cur === 'bill' && credit" :title="t('pc_title')" acc="violet" class="mb">
        <div class="row" style="gap:14px;flex-wrap:wrap"><span class="mute">{{ t('pc_balance') }}</span><b style="font-size:20px" dir="ltr">{{ money(credit.balance) }} {{ credit.currencies.main }}</b><span class="sp"></span>
            <template v-if="credit.can_receive">
                <button type="button" class="btn soft sm" @click="startAdvance"><Icon name="plus" size="sm" />{{ t('pc_advance') }}</button>
                <button v-if="credit.balance > 0" type="button" class="btn line sm" @click="startRefund">{{ t('pc_refund') }}</button>
            </template></div>
        <div v-if="credit.can_receive && !credit.has_shift" class="small mute" style="margin-top:8px">{{ t('py_no_shift') }} <Link href="/cashier" class="b">{{ t('py_open_shift') }}</Link></div>
        <CreditSources :sources="credit.sources" />
    </Card>
    <Card v-if="cur === 'bill' && packages.length" :title="t('pt_packages')" acc="teal" class="mb" pad0>
        <div class="tw"><table class="tbl dense"><tbody>
            <tr v-for="k in packages" :key="k.id"><td><Link :href="`/packages/${k.id}`" class="b">{{ nm(k) }}</Link><span v-if="k.elsewhere" class="bd mute nodot" data-elsewhere style="margin-inline-start:6px">{{ nm(k.elsewhere) }}</span><div class="xs mute" dir="ltr">{{ k.number }}</div></td>
                <td class="num" dir="ltr">{{ k.used }} / {{ k.total }}</td><td><span class="bd nodot" :class="{ active: 'ok', completed: 'mute', expired: 'warn', cancelled: 'bad' }[k.status]">{{ t('pk_state_' + k.status) }}</span></td></tr>
        </tbody></table></div>
    </Card>
    <Card v-if="cur === 'bill'" :title="t('pt_tab_bill')" acc="green" pad0>
        <div v-if="invoices.length" class="tw" style="border:0;box-shadow:none">
            <table class="tbl">
                <thead><tr><th>{{ t('inv_col_no') }}</th><th class="num">{{ t('inv_col_total') }}</th><th class="num">{{ t('inv_col_patient_share') }}</th><th class="num">{{ t('inv_col_insurer_share') }}</th><th v-if="show_due" class="num">{{ t('inv_col_due') }}</th><th>{{ t('inv_col_status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="i in invoices" :key="i.id">
                        <td><component :is="i.elsewhere ? 'span' : Link" :href="i.elsewhere ? undefined : `/invoices/${i.id}`" class="b" dir="ltr">{{ i.number ?? t('inv_no_number') }}</component><span v-if="i.elsewhere" class="bd mute nodot" data-elsewhere style="margin-inline-start:6px">{{ nm(i.elsewhere) }}</span><div class="xs mute" dir="ltr">{{ i.date }}</div></td>
                        <td class="num" dir="ltr"><b>{{ money(i.total) }}</b> <span class="xs mute">{{ i.currency }}</span></td>
                        <td class="num" dir="ltr">{{ money(i.patient_share) }}</td>
                        <td class="num" dir="ltr">{{ i.insurer_share ? money(i.insurer_share) : '—' }}</td>
                        <td v-if="show_due" class="num" dir="ltr" data-due><b :class="{ neg: i.due > 0 }">{{ i.due === null ? '—' : money(i.due) }}</b> <span v-if="i.due !== null" class="xs mute">{{ credit?.currencies.main }}</span></td>
                        <td><span class="bd" :class="{ draft: 'mute', issued: 'ok', cancelled: 'bad' }[i.status]">{{ t('inv_status_' + i.status) }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-else class="empty">{{ t('pt_empty_invoices') }}</div>
    </Card>

    <!-- Documents -->
    <div v-if="cur === 'doc'" class="grid g3">
        <Card v-for="(d, i) in documents" :key="d.id">
            <div class="row">
                <span class="av" :style="{ background: `var(--${fileColor(i)})` }"><Icon :name="fileIcon(d)" /></span>
                <div style="min-width:0;flex:1"><div class="b" style="overflow-wrap:anywhere">{{ d.name }}</div><div class="small mute"><span dir="ltr">{{ d.date }} · {{ kb(d.size) }}</span></div></div>
            </div>
            <div class="row" style="margin-top:10px;gap:6px">
                <a :href="`/patients/${patient.id}/documents/${d.id}`" class="btn line xs"><Icon name="download" size="sm" />{{ t('pt_doc_download') }}</a>
                <button type="button" class="btn ghost xs" @click="remove(d)"><Icon name="trash" size="sm" />{{ t('pt_doc_remove') }}</button>
            </div>
        </Card>
        <button type="button" class="card dashed" @click="picker.click()"><Icon name="upload" />{{ t('pt_docs_upload') }}</button>
        <input ref="picker" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" hidden @change="upload">
        <FieldError of="file" />
        <div v-if="!documents.length" class="small mute" style="grid-column:1/-1">{{ t('pt_docs_none') }}</div>
    </div>

    <Modal v-if="payerOpen" @close="payerOpen = false">
        <form class="mdl" @submit.prevent="savePayer" novalidate>
            <div class="mh"><h3>{{ t('pt_payer_change') }} — {{ pn(patient) }}</h3><span class="sp"></span>
                <button class="ib" type="button" :aria-label="t('close')" @click="payerOpen = false"><Icon name="x" /></button></div>
            <div class="mc">
                <p class="small mute" style="margin-bottom:12px">{{ t('pt_payer_explain') }}</p>
                <div class="seg" style="margin-bottom:14px">
                    <button v-for="k in ['cash', 'insurance', 'corporate']" :key="k" type="button" :class="{ on: pf.payer_type === k }" @click="choosePayer(k)">{{ t('pt_pay_' + k) }}</button>
                </div>
                <div v-if="pf.errors.payer_type" class="err" style="margin-bottom:10px">{{ pf.errors.payer_type }}</div>
                <div class="form">
                    <template v-if="pf.payer_type !== 'cash'">
                        <div class="fld"><label>{{ t('pt_l_insurer') }}</label><select v-model="pf.insurer_id" class="inp"><option value="">{{ t('pt_insurer_pick') }}</option><option v-for="i in payersOf" :key="i.id" :value="i.id">{{ nm(i) }}</option></select><div v-if="pf.errors.insurer_id" class="err">{{ pf.errors.insurer_id }}</div></div>
                        <div class="fld"><label>{{ t('pt_l_member') }}</label><input v-model="pf.member_number" class="inp" dir="ltr"><FieldError of="member_number" /></div>
                        <div class="fld"><label>{{ t('pt_l_card_exp') }}</label><input v-model="pf.card_expiry" class="inp" type="date" dir="ltr"><FieldError of="card_expiry" /></div>
                    </template>
                    <div class="fld"><label>{{ t('pt_payer_effective') }}</label><input v-model="pf.starts_on" class="inp" type="date" dir="ltr" :max="today()"><div v-if="pf.errors.starts_on" class="err">{{ pf.errors.starts_on }}</div></div>
                    <div class="fld full"><label>{{ t('pt_payer_note') }}</label><input v-model="pf.note" class="inp"><FieldError of="note" /></div>
                    <label class="full row small" style="gap:10px;cursor:pointer"><span class="cb" :class="{ on: pf.correction }" role="checkbox" :aria-checked="pf.correction" tabindex="0" @click="pf.correction = !pf.correction" @keydown.space.prevent="pf.correction = !pf.correction"></span>{{ t('pt_payer_correction') }}</label>
                </div>
            </div>
            <div class="mf">
                <button class="btn line" type="button" @click="payerOpen = false">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="pf.processing">{{ t('save') }}</button>
            </div>
        </form>
    </Modal>

    <Modal v-if="adv" @close="adv = false">
        <form class="mdl" @submit.prevent="submitAdvance" novalidate>
            <div class="mh"><h3>{{ t('pc_advance') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="adv = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="chips" style="margin-bottom:12px"><button v-for="k in METHODS" :key="k" type="button" class="chip" :class="{ on: af.method === k }" @click="af.method = k">{{ t('py_m_' + k) }}</button></div>
                <div class="form">
                    <div class="fld"><label>{{ t('py_amount') }}</label><input v-model="af.amount" class="inp" type="number" min="0" step="0.01" dir="ltr"><div v-if="af.errors.amount" class="err">{{ af.errors.amount }}</div></div>
                    <div v-if="credit.currencies.extra.length" class="fld"><label>{{ t('py_currency') }}</label>
                        <select :value="af.currency" class="inp" @change="chooseAdvCurrency($event.target.value)"><option :value="credit.currencies.main">{{ credit.currencies.main }}</option><option v-for="c in credit.currencies.extra" :key="c" :value="c">{{ c }}</option></select></div>
                    <div v-if="af.currency && af.currency !== credit.currencies.main" class="fld"><label>{{ t('py_rate', { main: credit.currencies.main, code: af.currency }) }}</label><input v-model="af.exchange_rate" class="inp" type="number" min="0" step="0.0001" dir="ltr"><div v-if="af.errors.exchange_rate" class="err">{{ af.errors.exchange_rate }}</div></div>
                    <div class="fld"><label>{{ t('py_reference') }}</label><input v-model="af.reference" class="inp" dir="ltr"><FieldError of="reference" /></div>
                </div>
                <div class="hint" style="margin-top:8px">{{ t('py_credit_hint') }}</div><div v-if="af.errors.shift" class="err">{{ af.errors.shift }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="adv = false">{{ t('cancel') }}</button><button class="btn green" type="submit" :disabled="af.processing">{{ t('py_record') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="rfd" @close="rfd = false">
        <form class="mdl" @submit.prevent="submitRefund" novalidate>
            <div class="mh"><h3>{{ t('pc_refund') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="rfd = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="chips" style="margin-bottom:12px"><button v-for="k in METHODS" :key="k" type="button" class="chip" :class="{ on: rf.method === k }" @click="rf.method = k">{{ t('py_m_' + k) }}</button></div>
                <div class="form"><div class="fld"><label>{{ t('py_amount') }}</label><input v-model="rf.amount" class="inp" type="number" min="0" step="0.01" dir="ltr"><div v-if="rf.errors.amount" class="err">{{ rf.errors.amount }}</div></div>
                    <div class="fld"><label>{{ t('py_reference') }}</label><input v-model="rf.reference" class="inp" dir="ltr"><FieldError of="reference" /></div></div>
                <div v-if="rf.errors.shift" class="err" style="margin-top:8px">{{ rf.errors.shift }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="rfd = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="rf.processing">{{ t('pc_refund') }}</button></div>
        </form>
    </Modal>
</template>

