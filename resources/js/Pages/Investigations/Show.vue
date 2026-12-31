<script setup>
import { computed, nextTick, reactive, watch } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';
import { listChanges } from '@/lib/listChanges';
import { resultFlag } from '@/lib/resultFlags';

// One lab request (type the results) or one scan (write the report). Same screen for both.
const props = defineProps({ inv: Object, previous: Object, suppliers: Array, steps: Array, can_start: Boolean, can_write: Boolean, can_reopen: Boolean, can_delete: Boolean, can_invoices: { type: Boolean, default: false }, branch: { type: Object, default: null }, base: String });
const { t, nm, pn } = useT();
const page = usePage();

const isLab = props.inv.kind === 'lab';
const finished = computed(() => props.inv.status === props.steps[2]);
const stepIndex = computed(() => props.steps.indexOf(props.inv.status));
const errors = computed(() => page.props.errors ?? {});

const fresh = () => ({
    values: Object.fromEntries(props.inv.results.map((r) => [r.id, r.value ?? ''])),
    comment: props.inv.comment ?? '', findings: props.inv.findings ?? '', impression: props.inv.impression ?? '',
    external: !!props.inv.external, supplier_id: props.inv.supplier?.id ?? '', external_cost: props.inv.external_cost ?? '', external_ref: props.inv.external_ref ?? '',
});
const form = reactive(fresh());

/* Two people may have the same request open: only what was changed here is written, and `was` says what it held before. The outside lab is one group.
   A box somebody else changed too is refused once: their text is shown, then the next save is made knowing it. */
const TEXTS = ['comment', 'findings', 'impression'];
const OUTSIDE = ['external', 'supplier_id', 'external_cost', 'external_ref'];
const rows = (d) => ({ ...Object.fromEntries(Object.entries(d.values).map(([id, v]) => [`values.${id}`, v])), ...Object.fromEntries(TEXTS.map((k) => [k, d[k]])), outside: OUTSIDE.map((k) => d[k]) });
const put = (d, key) => {
    if (key === 'outside') OUTSIDE.forEach((k) => (form[k] = d[k]));
    else if (key.startsWith('values.')) form.values[key.slice(7)] = d.values[key.slice(7)];
    else form[key] = d[key];
};
const list = listChanges(rows(form));
const theirs = reactive({});
let sent = {};
const same = (a, b) => JSON.stringify([a ?? ''].flat().map((v) => String(v ?? '').trim())) === JSON.stringify([b ?? ''].flat().map((v) => String(v ?? '').trim()));       // the server drops the spaces at the ends
const was = () => {
    const base = list.accepted(); const now = rows(form); const keys = list.touched(now);
    sent = Object.fromEntries(keys.map((k) => [k, now[k]]));
    return { values: Object.fromEntries(keys.filter((k) => k.startsWith('values.')).map((k) => [k.slice(7), base[k]])), ...Object.fromEntries(keys.filter((k) => TEXTS.includes(k)).map((k) => [k, base[k]])), ...(keys.includes('outside') ? { outside: true } : {}) };
};
// what the others saved meanwhile comes into the boxes that were not touched here
watch(() => props.inv, () => {
    const now = fresh(); const next = rows(now); const base = list.accepted(); const mine = rows(form);
    Object.keys(next).filter((k) => JSON.stringify(mine[k] ?? '') === JSON.stringify(base[k] ?? '')).forEach((k) => { put(now, k); base[k] = next[k]; });
    list.saved(base);
});
const answered = {
    preserveScroll: true,
    onSuccess: () => { list.saved({ ...list.accepted(), ...sent }); Object.keys(theirs).forEach((k) => delete theirs[k]); },
    onError: async (refused) => {
        await nextTick();                                              // the page shows what the server holds now
        const now = fresh(); const next = rows(now); const base = list.accepted();
        Object.keys(sent).filter((k) => same(next[k], sent[k])).forEach((k) => { base[k] = next[k]; });       // kept with the refusal: what is there now is ours
        (refused.clash ?? '').split(',').filter((k) => k in next).forEach((k) => { base[k] = next[k]; if (TEXTS.includes(k)) theirs[k] = next[k] || '—'; });
        list.saved(base);
    },
};

const payload = () => ({
    values: { ...form.values }, comment: form.comment, findings: form.findings, impression: form.impression,
    external: form.external, supplier_id: form.external && form.supplier_id ? Number(form.supplier_id) : null,
    external_cost: form.external && form.external_cost !== '' ? Number(form.external_cost) : null, external_ref: form.external ? form.external_ref : null, was: was(),
});

const url = (suffix = '') => `/investigations/${props.inv.id}${suffix}`;
const save = () => router.put(url(), payload(), answered);
const release = () => router.post(url('/release'), payload(), answered);
const start = () => router.post(url('/start'), {}, { preserveScroll: true });
const reopen = () => router.post(url('/reopen'), {}, { preserveScroll: true });
const remove = () => { if (window.confirm(t('lx_remove_confirm'))) router.delete(url()); };
const attach = (e) => { const file = e.target.files?.[0]; if (file) router.post(url('/files'), { file }, { forceFormData: true, preserveScroll: true }); e.target.value = ''; };
const dropFile = (f) => window.confirm(t('pt_doc_confirm', { name: f.name })) && router.delete(url(`/files/${f.id}`), { preserveScroll: true });

// the mark shown next to a result: live while typing, from the server once finished
const markOf = (r) => (props.can_write ? resultFlag(form.values[r.id], r.ref_low, r.ref_high) : r.flag);
const MARK = { high: ['bad', 'lx_flag_high'], low: ['warn', 'lx_flag_low'], normal: ['ok', 'lx_flag_normal'] };
const before = (r) => props.previous?.values?.[r.name] ?? null;
const billed = computed(() => (props.inv.bill && !props.inv.bill.cancelled ? props.inv.bill : null));        // a cancelled bill asks for the cost again
const BADGE = { requested: 'warn', sample: 'info', scanned: 'info', released: 'ok', reported: 'ok' };
</script>

<template>
    <Head :title="`${inv.number} — ${nm(inv)}`" />
    <PageHeader :title="nm(inv)" :subtitle="`${inv.number} · ${pn(inv.patient)}`">
        <Link :href="base" class="btn line"><Icon name="chevd" size="sm" />{{ t('lx_back') }}</Link>
        <Link v-if="finished" :href="url('/report')" class="btn" data-act="print"><Icon name="print" size="sm" />{{ t('lx_btn_print') }}</Link>
        <button v-if="can_reopen" type="button" class="btn line" data-act="reopen" @click="reopen"><Icon name="edit" size="sm" />{{ t('lx_btn_reopen') }}</button>
    </PageHeader>

    <div class="stepper">
        <div v-for="(s, i) in steps" :key="s" :data-n="i + 1" :class="{ done: i < stepIndex || finished, on: i === stepIndex && !finished }">{{ t('lx_st_' + s) }}</div>
    </div>

    <div v-if="branch" class="note" role="status" style="margin-bottom:16px" data-other-branch><Icon name="lock" size="sm" /><span>{{ t('lx_other_branch', { branch: nm(branch) }) }}{{ finished ? '' : ` ${t('lx_other_branch_open')}` }}</span></div>

    <div v-if="errors.status || errors.results || errors.findings || errors.external_cost || errors.supplier_id" class="note bad" style="margin-bottom:16px" data-errors>
        <Icon name="alert" size="sm" /><span>{{ errors.status || errors.results || errors.findings || errors.external_cost || errors.supplier_id }}</span>
    </div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <!-- laboratory: the values -->
            <Card v-if="isLab" :title="t('lx_results')" acc="teal">
                <div class="tw" style="border:0;box-shadow:none">
                    <table class="tbl dense">
                        <thead><tr>
                            <th>{{ t('lx_col_value') }}</th><th>{{ t('lx_col_result') }}</th><th>{{ t('lx_col_unit') }}</th><th>{{ t('lx_col_normal') }}</th><th>{{ t('lx_col_mark') }}</th>
                            <th v-if="previous">{{ t('lx_col_prev') }}</th>
                        </tr></thead>
                        <tbody>
                            <tr v-for="r in inv.results" :key="r.id">
                                <td class="b">{{ nm(r) }}</td>
                                <td><input v-if="can_write" v-model="form.values[r.id]" class="inp sm" style="min-width:90px" :name="`value-${r.id}`" :placeholder="t('lx_result_ph')" :aria-label="t('lx_result_ph')" dir="ltr" autocomplete="off">
                                    <b v-else dir="ltr">{{ r.value ?? '—' }}</b><FieldError :of="`values.${r.id}`" /></td>
                                <td dir="ltr">{{ r.unit || '' }}</td>
                                <td dir="ltr">{{ r.range }}</td>
                                <td><span v-if="markOf(r)" class="bd" :class="MARK[markOf(r)][0]" :data-flag="markOf(r)">{{ t(MARK[markOf(r)][1]) }}</span></td>
                                <td v-if="previous" dir="ltr" class="mute">{{ before(r) ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="previous" class="hint" style="margin-top:8px">{{ t('lx_prev_note', { date: previous.date }) }} · <span dir="ltr">{{ previous.number }}</span></div>
                <div v-if="can_write" class="hint" style="margin-top:8px">{{ t('lx_results_hint') }}</div>
            </Card>

            <!-- radiology: the report -->
            <Card v-else :title="t('lx_findings')" acc="violet">
                <div class="form" style="grid-template-columns:1fr">
                    <div class="fld"><label>{{ t('lx_findings') }}</label>
                        <textarea v-if="can_write" v-model="form.findings" class="inp" name="findings" rows="7" :placeholder="t('lx_findings_ph')" :aria-label="t('lx_findings_ph')"></textarea>
                        <div v-if="theirs.findings" class="note" role="status" data-theirs="findings"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('lx_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.findings }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="delete theirs.findings"><Icon name="x" size="sm" /></button></div>
                        <div v-if="!can_write" style="white-space:pre-wrap">{{ inv.findings }}</div></div>
                    <div class="fld"><label>{{ t('lx_impression') }}</label>
                        <textarea v-if="can_write" v-model="form.impression" class="inp" name="impression" rows="4" :placeholder="t('lx_impression_ph')" :aria-label="t('lx_impression_ph')"></textarea>
                        <div v-if="theirs.impression" class="note" role="status" data-theirs="impression"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('lx_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.impression }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="delete theirs.impression"><Icon name="x" size="sm" /></button></div>
                        <div v-if="!can_write" style="white-space:pre-wrap">{{ inv.impression }}</div><FieldError of="impression" /></div>
                </div>
            </Card>

            <Card v-if="can_write || inv.comment" :title="t('lx_comment')" acc="blue">
                <textarea v-if="can_write" v-model="form.comment" class="inp" name="comment" :aria-label="t('lx_comment')" rows="3"></textarea>
                        <div v-if="theirs.comment" class="note" role="status" data-theirs="comment"><Icon name="info" size="sm" /><div style="flex:1;min-width:0">{{ t('lx_wrote_meanwhile') }}<div class="b" dir="auto" style="white-space:pre-wrap;overflow-wrap:anywhere;margin-top:4px">{{ theirs.comment }}</div></div><button type="button" class="ib" :aria-label="t('close')" @click="delete theirs.comment"><Icon name="x" size="sm" /></button></div>
                <div v-if="!can_write" style="white-space:pre-wrap">{{ inv.comment }}</div>
            </Card>

            <Card :title="t('lx_files')" acc="blue">
                <ul v-if="inv.files.length" class="plainlist" style="list-style:none;padding:0;margin:0 0 10px">
                    <li v-for="f in inv.files" :key="f.id" class="row" style="padding:8px 0;border-bottom:1px solid var(--line)">
                        <Icon name="clip" size="sm" /><a :href="url(`/files/${f.id}`)" class="b">{{ f.name }}</a>
                        <span class="sp"></span>
                        <button v-if="can_write" type="button" class="btn ghost xs" data-act="drop-file" @click="dropFile(f)">{{ t('lx_file_remove') }}</button>
                    </li>
                </ul>
                <div v-else class="mute small" style="margin-bottom:10px">{{ t('lx_file_none') }}</div>
                <template v-if="can_write">
                    <label class="btn line sm" style="cursor:pointer"><Icon name="clip" size="sm" />{{ t('lx_file_add') }}<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" style="display:none" @change="attach"></label><FieldError of="file" />
                    <div class="hint" style="margin-top:6px">{{ t('lx_file_hint') }}</div>
                </template>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card acc="green">
                <Person :name="pn(inv.patient)" :idx="inv.patient.id"><template #sub><span dir="ltr">{{ inv.patient.code }}</span></template></Person>
                <dl class="kv" style="margin-top:14px">
                    <dt>{{ t('lx_col_status') }}</dt><dd><span class="bd" :class="BADGE[inv.status]">{{ t('lx_st_' + inv.status) }}</span></dd>
                    <dt>{{ t('lx_ordered_by') }}</dt><dd>{{ inv.ordered_by || '—' }}</dd>
                    <dt>{{ t('lx_requested_at') }}</dt><dd dir="ltr">{{ inv.requested_date }} {{ inv.requested }}</dd>
                    <template v-if="inv.started_at"><dt>{{ t('lx_started') }}</dt><dd dir="ltr">{{ inv.started_at }}</dd></template>
                    <template v-if="inv.released_at"><dt>{{ t(isLab ? 'lx_released_on' : 'lx_signed_on') }}</dt><dd dir="ltr">{{ inv.released_at }}<span v-if="inv.released_by" dir="auto"> · {{ inv.released_by }}</span></dd></template>
                </dl>
                <div v-if="inv.charged_at" class="hint" style="margin-top:10px" data-charged>{{ t('lx_charged_note', { date: inv.charged_at }) }}
                    <Link v-if="can_invoices && inv.invoice" :href="`/invoices/${inv.invoice.id}`" class="b">{{ t('lx_charged_link') }}</Link></div>
                <div v-else-if="!branch" class="hint" style="margin-top:10px" data-not-charged>{{ t(isLab ? 'lx_charge_when_lab' : 'lx_charge_when_rad') }}</div>
                <div v-if="inv.from_visit" class="hint" style="margin-top:10px">{{ t('lx_from_visit', { date: inv.visit_date }) }}</div>
                <div v-else class="note" style="margin-top:12px"><Icon name="info" size="sm" /><span>{{ t('lx_walkin_note') }}</span></div>
            </Card>

            <Card v-if="can_write || inv.external" :title="t(isLab ? 'lx_outside_lab' : 'lx_outside_rad')" acc="violet">
                <template v-if="can_write && !billed">
                    <div class="setup-row">
                        <div style="flex:1"><div class="t">{{ t('lx_outside_tick') }}</div></div>
                        <button type="button" class="sw" :class="{ on: form.external }" role="switch" :aria-checked="form.external" :aria-label="t('lx_outside_tick')" data-act="toggle-outside" @click="form.external = !form.external"></button>
                    </div>
                    <div v-if="form.external" class="form" style="grid-template-columns:1fr;margin-top:12px">
                        <div class="fld"><label>{{ t('lx_outside_supplier') }}</label>
                            <select v-model="form.supplier_id" class="inp" name="supplier_id"><option value="">{{ t('lx_pick_supplier') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ nm(s) }}</option></select></div>
                        <div class="fld"><label>{{ t('lx_outside_cost') }}</label><input v-model="form.external_cost" class="inp" name="external_cost" type="number" min="0" step="0.01" dir="ltr"></div>
                        <div class="fld"><label>{{ t('lx_outside_ref') }}</label><input v-model="form.external_ref" class="inp" name="external_ref" dir="ltr"><FieldError of="external_ref" /></div>
                        <div class="hint">{{ t('lx_outside_hint') }}</div>
                    </div>
                </template>
                <dl v-else class="kv">
                    <dt>{{ t('lx_outside_supplier') }}</dt><dd>{{ inv.supplier ? nm(inv.supplier) : '—' }}</dd>
                    <dt>{{ t('lx_outside_cost') }}</dt><dd dir="ltr">{{ inv.external_cost ?? '—' }}</dd>
                    <template v-if="inv.external_ref"><dt>{{ t('lx_outside_ref') }}</dt><dd dir="ltr">{{ inv.external_ref }}</dd></template>
                </dl>
                <div v-if="inv.bill?.cancelled && can_write" class="note" style="margin-top:10px" data-bill-cancelled><Icon name="info" size="sm" /><span>{{ t('lx_outside_cancelled', { number: inv.bill.number }) }}</span></div>
                <div v-if="billed" class="hint" style="margin-top:10px">{{ t('lx_outside_billed', { number: billed.number }) }}</div>
            </Card>

            <Card v-if="can_start || can_write || can_delete" acc="blue">
                <div class="col" style="gap:10px">
                    <button v-if="can_start" type="button" class="btn" style="width:100%" data-act="start" @click="start"><Icon name="check" size="sm" />{{ t(isLab ? 'lx_btn_sample' : 'lx_btn_scan') }}</button>
                    <button v-if="can_write" type="button" class="btn line" style="width:100%" data-act="save" @click="save">{{ t('lx_btn_save') }}</button>
                    <button v-if="can_write" type="button" class="btn" style="width:100%" data-act="release" @click="release"><Icon name="check" size="sm" />{{ t(isLab ? 'lx_btn_release' : 'lx_btn_sign') }}</button>
                    <button v-if="can_delete" type="button" class="btn ghost" style="width:100%" data-act="remove" @click="remove">{{ t('lx_btn_remove') }}</button>
                </div>
            </Card>
        </div>
    </div>
</template>
