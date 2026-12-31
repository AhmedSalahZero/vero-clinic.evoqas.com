<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { money, today } from '@/lib/format';

const props = defineProps({ claim: Object, lines: Array, payments: Array, writeoffs: Array, entries: Array, pay_default: Object, can: Object, methods: Array, currency: String });
const { t, nm, pn } = useT();

const badge = (s) => ({ draft: 'mute', submitted: 'info', pending: 'warn', approved: 'teal', rejected: 'bad', settled: 'ok', cancelled: 'mute' }[s] ?? 'mute');
const openLines = computed(() => props.lines.filter((l) => l.state === 'open'));
const errors = ref({});
const fail = { preserveScroll: true, onError: (e) => (errors.value = e) };
const done = (close) => ({ preserveScroll: true, onError: (e) => (errors.value = e), onSuccess: () => { errors.value = {}; close(); } });

// ── send to the insurer ──
const sending = ref(false);
const sf = reactive({ submitted_on: today(), reference: props.claim.reference ?? '' });
const submit = () => router.post(`/claims/${props.claim.id}/submit`, { submitted_on: sf.submitted_on, reference: sf.reference || null }, done(() => (sending.value = false)));

// ── the insurer's answer ──
const answering = ref(false);
const answers = reactive({});
const startAnswer = () => { openLines.value.forEach((l) => (answers[l.id] = { approved: l.claimed, reason: '' })); errors.value = {}; answering.value = true; };
const answer = () => router.post(`/claims/${props.claim.id}/respond`, { answers: openLines.value.map((l) => ({ claim_invoice_id: l.id, approved: answers[l.id].approved, reason: answers[l.id].reason || null })) }, done(() => (answering.value = false)));

// ── the insurer pays ──
const paying = ref(false);
const pf = reactive({ method: 'transfer', gross: '', withheld: '', reference: '', received_on: today() });
const edited = ref(false);
const estimate = computed(() => {
    const d = props.pay_default;
    return d.gross > 0 ? Math.round(((Number(pf.gross) || 0) / d.gross) * d.withheld * 100) / 100 : 0;
});
const taxShown = computed(() => (edited.value && pf.withheld !== '' ? Number(pf.withheld) : estimate.value));
const net = computed(() => Math.round(((Number(pf.gross) || 0) - taxShown.value) * 100) / 100);
const startPay = () => { Object.assign(pf, { method: 'transfer', gross: props.pay_default.gross, withheld: '', reference: '', received_on: today() }); edited.value = false; errors.value = {}; paying.value = true; };
const pay = () => router.post(`/claims/${props.claim.id}/pay`, { method: pf.method, gross: pf.gross, withheld: edited.value && pf.withheld !== '' ? pf.withheld : null, reference: pf.reference || null, received_on: pf.received_on }, done(() => (paying.value = false)));

// ── give up on an amount ──
const writing = ref(null);
const wf = reactive({ amount: '', reason: '' });
const startWrite = (l) => { writing.value = l; wf.amount = l.outstanding; wf.reason = l.reason ?? ''; errors.value = {}; };
const writeOff = () => router.post(`/claims/${props.claim.id}/writeoff`, { claim_invoice_id: writing.value.id, amount: wf.amount, reason: wf.reason }, done(() => (writing.value = null)));

// ── void a payment ──
const voiding = ref(null);
const voidReason = ref('');
const voidIt = () => router.post(`/claim-payments/${voiding.value.id}/void`, { reason: voidReason.value }, done(() => { voiding.value = null; voidReason.value = ''; }));

// ── the simple ones ──
const mark = () => router.post(`/claims/${props.claim.id}/pending`, {}, fail);
const resubmit = () => router.post(`/claims/${props.claim.id}/resubmit`, {}, fail);
const release = (l) => router.post(`/claims/${props.claim.id}/release`, { claim_invoice_id: l.id }, fail);
const removeLine = (l) => router.post(`/claims/${props.claim.id}/remove`, { invoice_id: l.invoice.id }, fail);
const destroy = () => router.delete(`/claims/${props.claim.id}`);

// ── add invoices to a draft ──
const adding = ref(false);
const waiting = ref([]);
const chosen = reactive({});
const startAdd = async () => {
    adding.value = true; Object.keys(chosen).forEach((k) => delete chosen[k]); errors.value = {};
    const { data } = await window.axios.get('/claims/claimable', { params: { insurer_id: props.claim.insurer.id } });
    waiting.value = data.invoices;
};
const addIds = computed(() => waiting.value.filter((i) => chosen[i.id]).map((i) => i.id));
const add = () => router.post(`/claims/${props.claim.id}/add`, { invoice_ids: addIds.value }, done(() => (adding.value = false)));
watch(() => props.claim.status, () => { errors.value = {}; });
</script>

<template>
    <Head :title="`${t('cl_title')} ${claim.number}`" />
    <PageHeader :title="claim.number" :subtitle="`${nm(claim.insurer)}${claim.reference ? ' · ' + claim.reference : ''}`">
        <Link href="/claims" class="btn ghost">{{ t('cl_back') }}</Link>
    </PageHeader>

    <div v-for="(m, k) in errors" :key="k" class="note bad" role="alert" style="margin-bottom:10px"><Icon name="alert" size="sm" /><span>{{ m }}</span></div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('cl_invoices')" acc="blue" pad0>
                <div class="tw" style="border:0;box-shadow:none">
                    <table class="tbl dense">
                        <thead><tr><th>{{ t('cl_inv_col') }}</th><th class="num">{{ t('cl_claimed') }}</th><th class="num">{{ t('cl_approved') }}</th><th class="num">{{ t('cl_paid') }}</th><th class="num">{{ t('cl_written_off') }}</th><th class="num">{{ t('cl_outstanding') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="l in lines" :key="l.id" :class="{ 'is-off': l.state === 'returned' }">
                                <td><Link :href="`/invoices/${l.invoice.id}`" class="b" dir="ltr" style="white-space:nowrap">{{ l.invoice.number }}</Link>
                                    <span v-if="l.state === 'returned'" class="bd mute nodot" style="margin-inline-start:6px">{{ t('cl_state_returned') }}</span>
                                    <div class="xs mute">{{ pn(l.invoice.patient) }} · <span dir="ltr">{{ l.invoice.date }}</span></div>
                                    <div v-if="l.reason" class="xs neg">{{ l.reason }}</div>
                                    <div v-if="can.edit || l.can_release || (can.writeoff && l.can_writeoff)" class="row" style="gap:6px;flex-wrap:wrap;margin-top:6px">
                                        <button v-if="can.edit" type="button" class="btn ghost xs" @click="removeLine(l)">{{ t('cl_remove') }}</button>
                                        <button v-if="l.can_release" type="button" class="btn soft xs" @click="release(l)">{{ t('cl_release') }}</button>
                                        <button v-if="can.writeoff && l.can_writeoff" type="button" class="btn line xs" @click="startWrite(l)">{{ t('cl_writeoff') }}</button>
                                    </div></td>
                                <td class="num" dir="ltr">{{ money(l.claimed) }}</td>
                                <td class="num" dir="ltr">{{ l.approved === null ? '—' : money(l.approved) }}</td>
                                <td class="num" dir="ltr">{{ money(l.paid) }}<div v-if="l.withheld > 0" class="xs mute">− {{ money(l.withheld) }}</div></td>
                                <td class="num" dir="ltr">{{ l.written_off > 0 ? money(l.written_off) : '—' }}</td>
                                <td class="num" dir="ltr"><b :class="{ neg: l.outstanding > 0 && claim.status === 'rejected' }">{{ l.state === 'open' ? money(l.outstanding) : '—' }}</b></td>
                            </tr>
                            <tr v-if="!lines.length"><td colspan="6" class="mute" style="text-align:center;padding:22px">{{ t('cl_none') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="can.edit" class="row" style="padding:12px 16px;gap:8px"><button type="button" class="btn soft sm" @click="startAdd"><Icon name="plus" size="sm" />{{ t('cl_add_invoices') }}</button></div>
            </Card>

            <Card :title="t('cl_payments')" acc="green" pad0>
                <div class="tw"><table class="tbl dense fit"><thead><tr><th>{{ t('cs_col_receipt') }}</th><th>{{ t('cl_pay_method') }}</th><th class="num">{{ t('cl_pay_gross') }}</th><th class="num">{{ t('cl_withheld') }}</th><th class="num">{{ t('cl_pay_net') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id" :class="{ 'is-off': p.status === 'voided' }">
                            <td><b dir="ltr" style="white-space:nowrap">{{ p.number }}</b><span v-if="p.status === 'voided'" class="bd bad nodot" style="margin-inline-start:6px">{{ t('py_voided') }}</span><div class="xs mute" dir="ltr">{{ p.received_on }}<template v-if="p.reference"> · {{ p.reference }}</template></div>
                                <button v-if="can.void && p.status === 'posted'" type="button" class="btn ghost xs" style="margin-top:6px" @click="voiding = p">{{ t('cl_void') }}</button></td>
                            <td>{{ t('cl_m_' + p.method) }}</td>
                            <td class="num" dir="ltr">{{ money(p.gross) }}</td><td class="num" dir="ltr">{{ p.withheld > 0 ? money(p.withheld) : '—' }}</td><td class="num" dir="ltr"><b>{{ money(p.net) }}</b></td>
                        </tr>
                        <tr v-if="!payments.length"><td colspan="5" class="mute" style="text-align:center;padding:20px">{{ t('cl_no_payments') }}</td></tr>
                    </tbody></table></div>
            </Card>

            <Card v-if="writeoffs.length" :title="t('cl_writeoffs')" acc="red" pad0>
                <div class="tw"><table class="tbl dense"><tbody><tr v-for="w in writeoffs" :key="w.id"><td><b dir="ltr">{{ w.invoice }}</b><div class="xs mute">{{ w.reason }} · {{ w.by }} · <span dir="ltr">{{ w.date }}</span></div></td><td class="num neg" dir="ltr">{{ money(w.amount) }}</td></tr></tbody></table></div>
            </Card>

            <Card :title="t('cl_entries')" acc="violet">
                <div v-for="e in entries" :key="e.id" class="jv">
                    <div class="row" style="gap:6px;flex-wrap:wrap"><b dir="ltr">{{ e.number }}</b><span class="xs mute" dir="ltr">{{ e.date }}</span><span v-if="e.reverses" class="bd warn nodot">{{ t('inv_entry_reversal') }}</span></div>
                    <div class="xs mute">{{ e.memo }}</div>
                    <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('inv_account') }}</th><th class="num">{{ t('inv_debit') }}</th><th class="num">{{ t('inv_credit') }}</th></tr></thead>
                        <tbody><tr v-for="(l, k) in e.lines" :key="k"><td><span class="xs mute" dir="ltr">{{ l.code }}</span> {{ nm(l) }}</td><td class="num" dir="ltr">{{ l.debit ? money(l.debit) : '' }}</td><td class="num" dir="ltr">{{ l.credit ? money(l.credit) : '' }}</td></tr></tbody></table></div>
                </div>
                <div v-if="!entries.length" class="small mute">{{ t('cl_entries_none') }}</div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('cl_title')" acc="green">
                <div class="row" style="gap:8px;flex-wrap:wrap"><span class="bd" :class="badge(claim.status)">{{ t('cl_status_' + claim.status) }}</span></div>
                <dl class="kv mt">
                    <dt>{{ t('cl_claimed') }}</dt><dd dir="ltr"><b>{{ money(claim.claimed) }} {{ currency }}</b></dd>
                    <dt>{{ t('cl_approved') }}</dt><dd dir="ltr">{{ claim.responded_on ? money(claim.approved) : '—' }}</dd>
                    <dt>{{ t('cl_paid') }}</dt><dd dir="ltr">{{ money(claim.paid) }}</dd>
                    <dt>{{ t('cl_withheld') }}</dt><dd dir="ltr">{{ money(claim.withheld) }}</dd>
                    <dt>{{ t('cl_written_off') }}</dt><dd dir="ltr">{{ money(claim.written_off) }}</dd>
                    <dt>{{ t('cl_payable') }}</dt><dd dir="ltr"><b>{{ money(claim.payable) }}</b></dd>
                    <template v-if="claim.rejected_left > 0"><dt>{{ t('cl_rejected_left') }}</dt><dd dir="ltr"><b class="neg">{{ money(claim.rejected_left) }}</b></dd></template>
                    <template v-if="claim.submitted_on"><dt>{{ t('cl_submitted_on') }}</dt><dd dir="ltr">{{ claim.submitted_on }}</dd></template>
                    <template v-if="claim.responded_on"><dt>{{ t('cl_responded_on') }}</dt><dd dir="ltr">{{ claim.responded_on }}</dd></template>
                </dl>
                <div class="col" style="gap:8px;margin-top:14px">
                    <button v-if="can.submit" type="button" class="btn green" @click="sending = true; errors = {}"><Icon name="check" size="sm" />{{ t('cl_submit') }}</button>
                    <button v-if="can.pending" type="button" class="btn line" @click="mark">{{ t('cl_mark_pending') }}</button>
                    <button v-if="can.respond" type="button" class="btn" @click="startAnswer">{{ t('cl_respond') }}</button>
                    <button v-if="can.pay" type="button" class="btn green" @click="startPay"><Icon name="cash" size="sm" />{{ t('cl_pay') }}</button>
                    <button v-if="can.resubmit" type="button" class="btn soft" @click="resubmit">{{ t('cl_resubmit') }}</button>
                    <button v-if="can.delete" type="button" class="btn ghost" @click="destroy">{{ t('cl_delete') }}</button>
                </div>
            </Card>
        </div>
    </div>

    <!-- send -->
    <Modal v-if="sending" @close="sending = false">
        <form class="mdl" @submit.prevent="submit" novalidate>
            <div class="mh"><h3>{{ t('cl_submit') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="sending = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form"><div class="fld"><label>{{ t('cl_submit_on') }}</label><input v-model="sf.submitted_on" class="inp" type="date" dir="ltr"><FieldError of="submitted_on" /></div>
                <div class="fld"><label>{{ t('cl_reference') }}</label><input v-model="sf.reference" class="inp" dir="ltr"><FieldError of="reference" /></div></div><FieldError of="claim invoices" /></div>
            <div class="mf"><button class="btn line" type="button" @click="sending = false">{{ t('cancel') }}</button><button class="btn green" type="submit">{{ t('cl_submit') }}</button></div>
        </form>
    </Modal>

    <!-- the insurer's answer -->
    <Modal v-if="answering" @close="answering = false">
        <form class="mdl w" @submit.prevent="answer" novalidate>
            <div class="mh"><h3>{{ t('cl_respond') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="answering = false"><Icon name="x" /></button></div>
            <div class="mc">
                <p class="small mute" style="margin-bottom:10px">{{ t('cl_respond_help') }}</p>
                <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('cl_inv_col') }}</th><th class="num">{{ t('cl_claimed') }}</th><th>{{ t('cl_approved_amount') }}</th><th>{{ t('cl_reason_why') }}</th></tr></thead>
                    <tbody><tr v-for="l in openLines" :key="l.id"><td dir="ltr">{{ l.invoice.number }}</td><td class="num" dir="ltr">{{ money(l.claimed) }}</td>
                        <td><input v-model="answers[l.id].approved" class="inp sm" :aria-label="t('cl_approved_amount')" type="number" min="0" :max="l.claimed" step="0.01" dir="ltr" style="width:120px"></td>
                        <td><input v-if="Number(answers[l.id].approved) < l.claimed" v-model="answers[l.id].reason" class="inp sm" :placeholder="t('cl_reason_why')" :aria-label="t('cl_reason_why')"></td></tr></tbody></table></div><FieldError of="answers claim" />
            </div>
            <div class="mf"><button class="btn line" type="button" @click="answering = false">{{ t('cancel') }}</button><button class="btn" type="submit">{{ t('cl_respond') }}</button></div>
        </form>
    </Modal>

    <!-- the insurer pays -->
    <Modal v-if="paying" @close="paying = false">
        <form class="mdl" @submit.prevent="pay" novalidate>
            <div class="mh"><h3>{{ t('cl_pay') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="paying = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="row mb" style="justify-content:space-between"><span class="mute">{{ t('cl_payable') }}</span><b style="font-size:22px" dir="ltr">{{ money(claim.payable) }} {{ currency }}</b></div>
                <div class="chips" style="margin-bottom:12px"><button v-for="m in methods" :key="m" type="button" class="chip" :class="{ on: pf.method === m }" @click="pf.method = m">{{ t('cl_m_' + m) }}</button></div><FieldError of="method" />
                <div class="form">
                    <div class="fld"><label>{{ t('cl_pay_gross') }}</label><input v-model="pf.gross" class="inp" type="number" min="0" step="0.01" dir="ltr"><FieldError of="gross claim" /></div>
                    <div class="fld"><label>{{ t('cl_pay_withheld') }}</label><input class="inp" type="number" min="0" step="0.01" dir="ltr" :value="edited ? pf.withheld : estimate" @input="pf.withheld = $event.target.value; edited = true"><FieldError of="withheld" /></div>
                    <div class="fld"><label>{{ t('cl_pay_date') }}</label><input v-model="pf.received_on" class="inp" type="date" dir="ltr"><FieldError of="received_on" /></div>
                    <div class="fld"><label>{{ t('cl_pay_reference') }}</label><input v-model="pf.reference" class="inp" dir="ltr"><FieldError of="reference" /></div>
                </div>
                <div class="row mt"><b>{{ t('cl_pay_net') }}</b><span class="sp"></span><b dir="ltr">{{ money(net) }} {{ currency }}</b></div>
                <div class="hint" style="margin-top:8px">{{ t('cl_pay_hint') }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="paying = false">{{ t('cancel') }}</button><button class="btn green" type="submit">{{ t('cl_pay') }}</button></div>
        </form>
    </Modal>

    <!-- write off -->
    <Modal v-if="writing" @close="writing = null">
        <form class="mdl" @submit.prevent="writeOff" novalidate>
            <div class="mh"><h3>{{ t('cl_writeoff') }} — <span dir="ltr">{{ writing.invoice.number }}</span></h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="writing = null"><Icon name="x" /></button></div>
            <div class="mc"><div class="form"><div class="fld"><label>{{ t('cl_writeoff_amount') }}</label><input v-model="wf.amount" class="inp" type="number" min="0" step="0.01" dir="ltr"><FieldError of="amount claim_invoice_id claim" /></div>
                <div class="fld full"><label>{{ t('cl_writeoff_why') }}</label><input v-model="wf.reason" class="inp"><FieldError of="reason" /></div></div>
                <div class="note" style="margin-top:12px"><Icon name="alert" size="sm" /><span>{{ t('cl_writeoff_note') }}</span></div></div>
            <div class="mf"><button class="btn line" type="button" @click="writing = null">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!wf.reason.trim()">{{ t('cl_writeoff') }}</button></div>
        </form>
    </Modal>

    <!-- void a payment -->
    <Modal v-if="voiding" @close="voiding = null">
        <form class="mdl" @submit.prevent="voidIt" novalidate>
            <div class="mh"><h3>{{ t('cl_void') }} — <span dir="ltr">{{ voiding.number }}</span></h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="voiding = null"><Icon name="x" /></button></div>
            <div class="mc"><div class="fld"><label>{{ t('cl_void_reason') }}</label><input v-model="voidReason" class="inp" required><FieldError of="reason payment claim" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="voiding = null">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!voidReason.trim()">{{ t('cl_void') }}</button></div>
        </form>
    </Modal>

    <!-- add invoices to a draft -->
    <Modal v-if="adding" @close="adding = false">
        <form class="mdl w" @submit.prevent="add" novalidate>
            <div class="mh"><h3>{{ t('cl_add_invoices') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="adding = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div v-if="!waiting.length" class="note"><Icon name="info" size="sm" /><span>{{ t('cl_no_claimable') }}</span></div>
                <div v-else class="tw"><table class="tbl dense"><thead><tr><th style="width:36px"></th><th>{{ t('cl_inv_col') }}</th><th>{{ t('inv_col_patient') }}</th><th class="num">{{ t('cl_due') }}</th></tr></thead>
                    <tbody><tr v-for="i in waiting" :key="i.id"><td><input v-model="chosen[i.id]" type="checkbox" :aria-label="i.number"></td><td dir="ltr">{{ i.number }}</td><td>{{ pn(i.patient) }}</td><td class="num" dir="ltr">{{ money(i.due) }}</td></tr></tbody></table></div>
                <FieldError of="invoice_ids invoices claim" />
            </div>
            <div class="mf"><button class="btn line" type="button" @click="adding = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!addIds.length">{{ t('cl_add_invoices') }}</button></div>
        </form>
    </Modal>
</template>
