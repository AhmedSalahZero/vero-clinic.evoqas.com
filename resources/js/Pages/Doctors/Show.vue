<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Tile from '@/Components/Tile.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// One doctor: what is waiting to be added, the statements, paying him, and how he is paid.
const props = defineProps({
    doctor: Object, contract: Object, history: Array, pending: Object, statements: Array, payments: Array, balance: Number, services: Array,
    categories: Array, default_categories: Array, today: String, currency: String, can_manage: Boolean, can_terms: Boolean, can_payroll: Boolean, payroll: Object,
    cash_branches: { type: Array, default: () => [] }, cash_branch: Number,
    receive_branches: { type: Array, default: () => [] }, receive_branch: Number,
});
const { t, nm } = useT();

// how he is paid — the form starts from the terms in force today
const form = reactive({
    starts_on: props.today,
    percent: props.contract?.percent ?? '',
    categories: [...(props.contract?.categories ?? props.default_categories)],
    fixed_monthly: props.contract?.fixed_monthly ?? '',
    in_payroll: !!props.contract?.in_payroll,
    notes: props.contract?.notes ?? '',
    fees: (props.contract?.fees ?? []).map((f) => ({ ...f })),
});
const toggleCat = (c) => { const i = form.categories.indexOf(c); i < 0 ? form.categories.push(c) : form.categories.splice(i, 1); };
const addFee = () => form.fees.push({ service_id: '', fee: '' });
const dropFee = (i) => form.fees.splice(i, 1);
const locked = computed(() => !props.can_payroll && !!props.contract?.in_payroll);   // part of his salary: not for a branch manager
const saveTerms = () => router.put(`/doctors/${props.doctor.id}/contract`, {
    starts_on: form.starts_on, percent: form.percent === '' ? null : Number(form.percent), categories: form.categories,
    fixed_monthly: form.fixed_monthly === '' ? null : Number(form.fixed_monthly), notes: form.notes || null,
    fees: form.fees.filter((f) => f.service_id !== '' || f.fee !== '').map((f) => ({ service_id: f.service_id === '' ? null : Number(f.service_id), fee: f.fee === '' ? null : Number(f.fee) })),
    ...(props.can_payroll ? { in_payroll: form.in_payroll } : {}),
}, { preserveScroll: true });

// paying him
const pay = reactive({ amount: props.balance > 0 ? props.balance : '', paid_from: 'cash', paid_on: props.today, reference: '', cash_branch_id: props.cash_branch ?? '' });
const cashOfWhich = computed(() => props.cash_branches.length > 0 && pay.paid_from === 'cash');      // he has no branch: whose cash pays him
const payAll = () => { pay.amount = props.balance > 0 ? props.balance : ''; };
const submitPay = () => router.post(`/doctors/${props.doctor.id}/pay`, { amount: Number(pay.amount), paid_from: pay.paid_from, paid_on: pay.paid_on, reference: pay.reference || null, ...(cashOfWhich.value ? { cash_branch_id: pay.cash_branch_id } : {}) }, { preserveScroll: true });

// he owes the clinic: a refund took off more than he had left. What is not added to his account yet changes how much
const owes = computed(() => Math.round(-props.balance * 100) / 100);
const showReceive = computed(() => props.can_manage && (owes.value > 0 || owes.value - (props.pending?.total ?? 0) > 0.004));
const back = reactive({ amount: '', received_in: 'cash', received_on: props.today, reference: '', cash_branch_id: props.receive_branch ?? '' });
watch(owes, (n) => { back.amount = n > 0 ? n : ''; }, { immediate: true });
const intoWhich = computed(() => props.receive_branches.length > 0 && back.received_in === 'cash');
const receiving = ref(false);
const submitReceive = () => router.post(`/doctors/${props.doctor.id}/receive`, { amount: Number(back.amount), received_in: back.received_in, received_on: back.received_on, reference: back.reference || null, ...(intoWhich.value ? { cash_branch_id: back.cash_branch_id } : {}) },
    { preserveScroll: true, onStart: () => { receiving.value = true; }, onFinish: () => { receiving.value = false; }, onSuccess: () => { back.reference = ''; } });

// cancelling a payment
const voiding = ref(null);
const voidReason = ref('');
const askVoid = (p) => { voiding.value = voiding.value === p.id ? null : p.id; voidReason.value = ''; };
const submitVoid = (p) => router.post(`/doctor-payments/${p.id}/void`, { reason: voidReason.value }, { preserveScroll: true, onSuccess: () => { voiding.value = null; voidReason.value = ''; } });

const terms = (h) => [
    h.percent !== null && t('dc_terms_percent', { p: h.percent }),
    h.fees_count && t('dc_terms_fees', { n: h.fees_count }),
    h.fixed_monthly && t(h.in_payroll ? 'dc_terms_fixed' : 'dc_terms_fixed_only', { amount: money(h.fixed_monthly) }),
].filter(Boolean).join(' · ');

const runOne = () => router.post('/doctors/run', { doctor_id: props.doctor.id }, { preserveScroll: true });
const earned = computed(() => props.statements.filter((s) => s.status === 'accrued').reduce((a, s) => a + s.total, 0));
const paid = computed(() => props.payments.filter((p) => p.status === 'posted').reduce((a, p) => a + p.amount, 0));
</script>

<template>
    <Head :title="`${doctor.name} — ${t('dc_title')}`" />
    <PageHeader :title="doctor.name" :subtitle="doctor.specialty ? nm(doctor, 'specialty') : ''">
        <Link href="/doctors" class="btn line"><Icon name="chevd" size="sm" />{{ t('dc_back') }}</Link>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('dc_earned')" :value="money(earned)" icon="briefcase" color="violet" :note="currency" />
        <Tile :label="t('dc_col_paid')" :value="money(paid)" icon="cash" color="green" :note="currency" />
        <Tile :label="t('dc_owe_title')" :value="money(balance)" icon="wallet" color="amber" :note="currency" />
    </div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('dc_pending')" acc="teal" data-card="pending">
                <template #acts><button v-if="can_manage && pending.rows.length" type="button" class="btn sm" data-act="run-one" @click="runOne">{{ t('dc_run_one') }}</button></template>
                <div v-if="pending.rows.length" class="tw"><table class="tbl dense">
                    <thead><tr><th>{{ t('dc_col_invoice') }}</th><th class="num">{{ t('dc_col_collected') }}</th><th class="num">{{ t('dc_col_earn') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="r in pending.rows" :key="r.invoice_id" data-pending-row>
                            <td dir="ltr"><span class="b">{{ r.number }}</span> <span class="mute xs">{{ r.invoice_date }}</span></td>
                            <td class="num" dir="ltr">{{ money(r.base) }}</td>
                            <td class="num" dir="ltr"><b :class="{ neg: r.commission < 0 }">{{ money(r.commission) }}</b></td>
                        </tr>
                        <tr class="tot"><td colspan="2">{{ t('dc_total') }}</td><td class="num" dir="ltr">{{ money(pending.total) }}</td></tr>
                    </tbody>
                </table></div>
                <div v-else class="mute small">{{ t('dc_pending_none') }}</div>
                <div class="hint" style="margin-top:8px">{{ t('dc_pending_hint') }}</div>
            </Card>

            <Card :title="t('dc_statements')" acc="blue" pad0>
                <div class="tw"><table class="tbl dense">
                    <tbody>
                        <tr v-for="s in statements" :key="s.id" data-statement>
                            <td><Link :href="`/commissions/${s.id}`" class="b" dir="ltr">{{ s.number }}</Link></td>
                            <td dir="ltr">{{ s.period_end }}</td>
                            <td class="num" dir="ltr">{{ money(s.total) }}</td>
                            <td><span class="bd nodot" :class="s.status === 'accrued' ? 'ok' : 'mute'">{{ t('dc_status_' + s.status) }}</span></td>
                        </tr>
                        <tr v-if="!statements.length"><td class="mute" style="text-align:center;padding:20px">{{ t('dc_none') }}</td></tr>
                    </tbody>
                </table></div>
            </Card>

            <Card v-if="payments.length" :title="t('dc_payments')" acc="green" pad0>
                <div class="tw"><table class="tbl dense">
                    <tbody>
                        <template v-for="p in payments" :key="p.id">
                            <tr data-payment :class="{ 'is-off': p.status === 'voided' }">
                                <td><span class="b" dir="ltr">{{ p.number }}</span><div class="xs mute" dir="ltr">{{ p.paid_on }} · {{ t(p.paid_from === 'cash' ? 'dc_cash_label' : 'dc_bank_label') }}<template v-if="p.reference"> · <bdi>{{ p.reference }}</bdi></template></div><div v-if="p.amount < 0" class="xs">{{ t('dc_received_label') }}</div></td>
                                <td class="num" dir="ltr">{{ money(Math.abs(p.amount)) }}</td>
                                <td class="num">
                                    <span v-if="p.status === 'voided'" class="bd mute nodot">{{ t('dc_status_cancelled') }}</span>
                                    <button v-else-if="can_manage && p.can_void !== false" type="button" class="btn ghost xs" data-act="void" @click="askVoid(p)">{{ t('dc_void') }}</button>
                                </td>
                            </tr>
                            <tr v-if="voiding === p.id" data-void-form><td colspan="3">
                                <div class="row" style="gap:8px"><input v-model="voidReason" class="inp" name="reason" :placeholder="t('dc_void_reason')" :aria-label="t('dc_void_reason')">
                                    <button type="button" class="btn sm" data-act="void-confirm" :disabled="!voidReason.trim()" @click="submitVoid(p)">{{ t('dc_void_confirm') }}</button></div><FieldError of="reason" />
                            </td></tr>
                        </template>
                    </tbody>
                </table></div>
            </Card>
        </div>

        <div class="col" style="gap:16px">
            <Card v-if="can_manage" :title="t('dc_pay_title')" acc="green" data-card="pay">
                <div v-if="balance > 0" class="form" style="grid-template-columns:1fr">
                    <div class="fld"><label>{{ t('dc_pay_amount') }} ({{ currency }})</label>
                        <div class="row" style="gap:8px"><input v-model="pay.amount" class="inp" name="amount" type="number" min="0" step="0.01" dir="ltr">
                            <button type="button" class="btn line sm" data-act="pay-all" @click="payAll">{{ t('dc_pay_all') }}</button></div><FieldError of="amount" /></div>
                    <div class="fld"><label>{{ t('dc_pay_from') }}</label>
                        <select v-model="pay.paid_from" class="inp" name="paid_from"><option value="cash">{{ t('dc_cash') }}</option><option value="bank">{{ t('dc_bank') }}</option></select><FieldError of="paid_from" /></div>
                    <div v-if="cashOfWhich" class="fld"><label>{{ t('px_f_cash_branch') }}</label><select v-model="pay.cash_branch_id" class="inp" name="cash_branch_id"><option v-for="b in cash_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                    <div class="fld"><label>{{ t('dc_pay_date') }}</label><input v-model="pay.paid_on" class="inp" name="paid_on" type="date" :max="today" dir="ltr"><FieldError of="paid_on" /></div>
                    <div class="fld"><label>{{ t('dc_pay_ref') }}</label><input v-model="pay.reference" class="inp" name="reference"><FieldError of="reference" /></div>
                    <button type="button" class="btn" data-act="pay" @click="submitPay"><Icon name="cash" size="sm" />{{ t('dc_pay_btn') }}</button>
                </div>
                <div v-else class="mute small">{{ t('dc_pay_none') }}</div>
            </Card>

            <Card v-if="showReceive" :title="t('dc_receive_title')" acc="amber" data-card="receive">
                <div v-if="pending.rows.length" class="mute small" data-receive-wait>{{ t('dc_receive_wait') }}</div>
                <div v-else class="form" style="grid-template-columns:1fr">
                    <div class="small" data-receive-owes>{{ t('dc_receive_owes') }} <b dir="ltr">{{ money(owes) }}</b> {{ currency }}<div v-if="can_terms" class="hint">{{ t('dc_receive_hint') }}</div></div>
                    <div class="fld"><label>{{ t('dc_pay_amount') }} ({{ currency }})</label><input v-model="back.amount" class="inp" name="back_amount" type="number" min="0" step="0.01" :max="owes" dir="ltr"><FieldError of="amount" /></div>
                    <div class="fld"><label>{{ t('dc_receive_in') }}</label>
                        <select v-model="back.received_in" class="inp" name="received_in"><option value="cash">{{ t('dc_cash') }}</option><option value="bank">{{ t('dc_bank') }}</option></select><FieldError of="received_in" /></div>
                    <div v-if="intoWhich" class="fld"><label>{{ t('fa_d_cash_branch') }}</label><select v-model="back.cash_branch_id" class="inp" name="back_branch_id"><option v-for="b in receive_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                    <div class="fld"><label>{{ t('dc_pay_date') }}</label><input v-model="back.received_on" class="inp" name="received_on" type="date" :max="today" dir="ltr"><FieldError of="received_on" /></div>
                    <div class="fld"><label>{{ t('dc_pay_ref') }}</label><input v-model="back.reference" class="inp" name="back_reference"><FieldError of="reference" /></div>
                    <button type="button" class="btn" data-act="receive" :disabled="receiving || !(Number(back.amount) > 0)" @click="submitReceive"><Icon name="cash" size="sm" />{{ t('dc_receive_btn') }}</button>
                </div>
            </Card>

            <Card :title="t('dc_card_terms')" acc="violet" data-card="terms">
                <template v-if="can_terms">
                    <div class="form" style="grid-template-columns:1fr">
                        <div class="fld"><label>{{ t('dc_f_start') }}</label><input v-model="form.starts_on" class="inp" name="starts_on" type="date" dir="ltr"><div class="hint">{{ t('dc_f_change_hint') }}</div><FieldError of="starts_on" /></div>
                        <div class="fld"><label>{{ t('dc_f_percent') }}</label><input v-model="form.percent" class="inp" name="percent" type="number" min="0" max="100" step="0.01" dir="ltr"><div class="hint">{{ t('dc_f_percent_hint') }}</div><FieldError of="percent" /></div>
                        <div class="fld"><label>{{ t('dc_f_cats') }}</label>
                            <div class="chips"><button v-for="c in categories" :key="c" type="button" class="chip" :class="{ on: form.categories.includes(c) }" :data-cat="c" @click="toggleCat(c)">{{ t('sv_cat_' + c) }}</button></div><FieldError of="categories" /></div>
                        <div class="fld"><label>{{ t('dc_f_fees') }}</label><div class="hint">{{ t('dc_f_fees_hint') }}</div>
                            <div v-for="(f, i) in form.fees" :key="i" class="row" data-fee-row style="gap:8px;margin-top:6px">
                                <select v-model="f.service_id" class="inp" name="service_id"><option value="">{{ t('dc_f_pick') }}</option><option v-for="s in services" :key="s.id" :value="s.id">{{ nm(s) }} · {{ money(s.price) }}</option></select>
                                <input v-model="f.fee" class="inp" name="fee" type="number" min="0" step="0.01" :placeholder="t('dc_f_fee')" :aria-label="t('dc_f_fee')" dir="ltr" style="max-width:110px">
                                <button type="button" class="btn ghost xs" data-act="drop-fee" @click="dropFee(i)">{{ t('dc_f_remove') }}</button>
                            </div>
                            <button type="button" class="btn line sm" data-act="add-fee" style="margin-top:8px;align-self:flex-start" @click="addFee"><Icon name="plus" size="sm" />{{ t('dc_f_fee_add') }}</button><FieldError of="fees" /></div>
                        <div class="fld"><label>{{ t('dc_f_fixed') }} ({{ currency }})</label><input v-model="form.fixed_monthly" class="inp" name="fixed_monthly" type="number" min="0" step="0.01" dir="ltr"><div v-if="can_payroll" class="hint">{{ t('dc_f_fixed_hint') }}</div><FieldError of="fixed_monthly" />
                            <template v-if="can_payroll">
                                <label class="row" style="gap:8px;margin-top:8px"><input v-model="form.in_payroll" type="checkbox" name="in_payroll" :disabled="!payroll?.linked && !form.in_payroll"> {{ t('dc_f_in_payroll') }}</label>
                                <div v-if="!payroll?.linked" class="hint">{{ t('dc_in_payroll_no_file') }}</div>
                                <div v-else-if="payroll.allowances.length" class="hint" data-allowances>{{ t('dc_f_in_payroll_has') }} <template v-for="(a, i) in payroll.allowances" :key="i"><template v-if="i"> · </template>{{ nm(a) }} <bdi>{{ money(a.amount) }}</bdi></template></div>
                            </template>
                            <div v-else-if="locked" class="hint">{{ t('dc_in_payroll_who') }}</div><FieldError of="in_payroll" /></div>
                        <div class="fld"><label>{{ t('dc_f_notes') }}</label><input v-model="form.notes" class="inp" name="notes"><FieldError of="notes" /></div>
                        <button type="button" class="btn" data-act="save-terms" :disabled="locked" @click="saveTerms"><Icon name="check" size="sm" />{{ t('dc_f_save') }}</button>
                    </div>
                </template>
                <dl v-else-if="contract" class="kv">
                    <dt>{{ t('dc_f_percent') }}</dt><dd dir="ltr">{{ contract.percent ?? '—' }}</dd>
                    <dt>{{ t('dc_f_fixed') }}</dt><dd dir="ltr">{{ contract.fixed_monthly ?? '—' }}</dd>
                </dl>
                <div v-else class="mute small">{{ t('dc_no_terms') }}</div>
            </Card>

            <Card v-if="history.length > 1" :title="t('dc_history')" acc="blue">
                <div v-for="h in history" :key="h.id" class="row small" data-history style="padding:4px 0">
                    <span dir="ltr">{{ h.starts_on }}</span><span class="sp"></span>
                    <span>{{ terms(h) }}</span>
                </div>
            </Card>
        </div>
    </div>
</template>
