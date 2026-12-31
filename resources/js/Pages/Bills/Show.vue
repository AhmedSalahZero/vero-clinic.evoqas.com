<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ bill: Object, currency: String, today: String, branch: Number, balances: Object, pay_branches: { type: Array, default: () => [] }, can_pay: Boolean });
const { t, nm } = useT();

const badge = (s) => ({ unpaid: 'warn', part: 'info', paid: 'ok', cancelled: 'mute' }[s] ?? 'mute');
const livePayments = () => props.bill.payments.filter((p) => p.status === 'posted').length;

// ── paying ──
const paying = ref(false);
const pf = useForm({ amount: '', paid_from: 'cash', paid_on: props.today, reference: '', ...(props.pay_branches.length ? { branch_id: props.branch } : {}) });
const cash = computed(() => props.pay_branches.find((b) => b.id === pf.branch_id)?.cash ?? props.balances.cash);
const openPay = () => { pf.amount = props.bill.balance; paying.value = true; };
const pay = () => pf.post(`/bills/${props.bill.id}/pay`, { preserveScroll: true, onSuccess: () => { paying.value = false; pf.reset(); } });

// ── voiding a payment / cancelling the bill (both need a reason) ──
const voiding = ref(null);
const cancelling = ref(false);
const reason = ref('');
const close = () => { voiding.value = null; cancelling.value = false; reason.value = ''; };
const submitReason = () => {
    if (!reason.value.trim()) return;
    const url = cancelling.value ? `/bills/${props.bill.id}/cancel` : `/bill-payments/${voiding.value.id}/void`;
    router.post(url, { reason: reason.value }, { preserveScroll: true, onSuccess: close });
};
</script>

<template>
    <Head :title="bill.number" />
    <PageHeader :title="bill.number" :subtitle="nm(bill.supplier)">
        <Link href="/bills" class="btn line">{{ t('px_back_bills') }}</Link>
        <button v-if="can_pay && bill.status !== 'cancelled' && livePayments() === 0 && !bill.asset" type="button" class="btn line" data-test="px-cancel-open" @click="cancelling = true">{{ t('px_cancel_bill') }}</button>
        <button v-if="can_pay && bill.balance > 0" type="button" class="btn" data-test="px-pay-open" @click="openPay">{{ t('px_pay') }}</button>
    </PageHeader>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card v-if="bill.asset" :title="t('fa_card_funding')" acc="violet" data-test="px-asset-bill">
                <div class="small" style="margin-bottom:8px"><Link :href="`/assets/${bill.asset.id}`" class="b" data-test="px-asset-link"><span dir="ltr">{{ bill.asset.code }}</span> · {{ nm(bill.asset) }}</Link></div>
                <div class="tw"><table class="tbl dense"><tbody>
                    <tr v-for="(r, i) in bill.plan" :key="r.id" data-test="px-plan-row">
                        <td class="mute" dir="ltr">#{{ i + 1 }} · {{ r.due_date }}</td><td class="num" dir="ltr">{{ money(r.amount) }}</td>
                        <td><span class="bd nodot" :class="r.remaining <= 0.004 ? 'ok' : r.paid > 0.004 ? 'warn' : 'mute'">{{ t(r.remaining <= 0.004 ? 'fa_plan_status_paid' : r.paid > 0.004 ? 'fa_plan_status_part' : 'fa_plan_status_due') }}</span></td>
                    </tr>
                </tbody></table></div>
            </Card>
            <Card v-if="!bill.asset || bill.lines.length" :title="t('px_lines')" acc="blue">
                <div class="tw"><table class="tbl dense"><tbody>
                    <tr v-for="(l, i) in bill.lines" :key="i" data-test="px-bill-line"><td>{{ l.description }}<div class="xs mute">{{ nm(l.category) }}</div></td><td class="num" dir="ltr">{{ money(l.amount) }}</td></tr>
                </tbody></table></div>
            </Card>
            <Card :title="t('px_payments')" acc="green">
                <div class="tw"><table class="tbl dense"><tbody>
                    <tr v-for="p in bill.payments" :key="p.id" data-test="px-payment" :style="p.status === 'voided' ? 'opacity:.55' : ''">
                        <td><b dir="ltr">{{ p.number }}</b><div class="xs mute" dir="ltr">{{ p.date }} · {{ t('px_from_' + p.paid_from) }}<template v-if="p.reference"> · {{ p.reference }}</template></div></td>
                        <td class="num" dir="ltr">{{ money(p.amount) }}</td>
                        <td style="text-align:end"><span v-if="p.status === 'voided'" class="bd mute">{{ t('px_voided') }}</span>
                            <button v-else-if="can_pay && p.can_void !== false" type="button" class="btn line sm" data-test="px-void-payment" @click="voiding = p">{{ t('px_void') }}</button></td>
                    </tr>
                    <tr v-if="!bill.payments.length"><td class="mute" style="text-align:center;padding:24px">{{ t('px_none') }}</td></tr>
                </tbody></table></div>
            </Card>
        </div>
        <div class="col sticky" style="gap:16px">
            <Card acc="teal">
                <dl class="kv" data-test="px-bill-summary">
                    <dt>{{ t('px_bf_date') }}</dt><dd dir="ltr">{{ bill.date }}</dd>
                    <template v-if="bill.due"><dt>{{ t('px_col_due') }}</dt><dd dir="ltr">{{ bill.due }}</dd></template>
                    <template v-if="bill.ref"><dt>{{ t('px_bf_ref') }}</dt><dd dir="ltr">{{ bill.ref }}</dd></template>
                    <template v-if="bill.shared"><dt>{{ t('px_f_branch') }}</dt><dd data-test="px-shared">{{ t('fa_shared') }}</dd></template>
                    <dt>{{ t('px_sum_net') }}</dt><dd dir="ltr">{{ money(bill.net) }} {{ currency }}</dd>
                    <template v-if="bill.vat > 0"><dt>{{ t('px_sum_vat') }} ({{ bill.vat_rate }}%)</dt><dd dir="ltr">{{ money(bill.vat) }} {{ currency }}</dd></template>
                    <template v-if="bill.wht > 0"><dt>{{ t('px_sum_wht') }} ({{ bill.wht_rate }}%)</dt><dd dir="ltr">− {{ money(bill.wht) }} {{ currency }}</dd></template>
                    <dt><b>{{ t('px_col_payable') }}</b></dt><dd dir="ltr"><b>{{ money(bill.payable) }} {{ currency }}</b></dd>
                    <dt>{{ t('px_col_paid') }}</dt><dd dir="ltr">{{ money(bill.paid) }} {{ currency }}</dd>
                    <dt><b>{{ t('px_col_balance') }}</b></dt><dd dir="ltr"><b data-test="px-balance">{{ money(bill.balance) }} {{ currency }}</b></dd>
                    <dt>{{ t('px_col_status') }}</dt><dd><span class="bd" :class="badge(bill.status)" data-test="px-status">{{ t('px_st_' + bill.status) }}</span></dd>
                </dl>
                <p v-if="bill.notes" class="small mt" style="white-space:pre-wrap" data-test="px-bill-notes"><span class="mute">{{ t('px_bf_notes') }}:</span> {{ bill.notes }}</p>
                <p v-if="bill.cancel_reason" class="mute xs mt">{{ bill.cancel_reason }}</p>
                <a v-if="bill.has_receipt" :href="`/bills/${bill.id}/receipt`" class="btn line" style="width:100%;margin-top:16px"><Icon name="folder" size="sm" />{{ t('px_receipt') }}</a>
            </Card>
        </div>
    </div>

    <Modal v-if="paying" class="no-print" @close="paying = false">
        <form class="mdl" novalidate @submit.prevent="pay">
            <div class="mh"><h3>{{ t('px_pay_title', { number: bill.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="paying = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('px_pay_amount') }} ({{ currency }})</label><input v-model="pf.amount" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="px-pay-amount"><div v-if="pf.errors.amount" class="err" data-test="px-pay-error">{{ pf.errors.amount }}</div></div>
                <div class="fld"><label>{{ t('px_pay_from') }}</label><div class="chips"><button v-for="k in ['cash', 'bank']" :key="k" type="button" class="chip" :class="{ on: pf.paid_from === k }" :data-test="'px-pay-' + k" @click="pf.paid_from = k">{{ t('px_from_' + k) }}</button></div><FieldError of="paid_from" /></div>
                <div v-if="pay_branches.length && pf.paid_from === 'cash'" class="fld"><label>{{ t('px_f_cash_branch') }}</label><select v-model="pf.branch_id" class="inp" data-test="px-pay-branch"><option v-for="b in pay_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                <div class="fld"><label>{{ t('px_pay_date') }}</label><input v-model="pf.paid_on" class="inp" type="date" dir="ltr" :max="today" data-test="px-pay-date"><FieldError of="paid_on" /></div>
                <div class="fld"><label>{{ t('px_pay_ref') }}</label><input v-model="pf.reference" class="inp" dir="ltr"><FieldError of="reference" /></div>
            </div>
            <p class="mute xs mt" data-test="px-available">{{ t('px_pay_available', { cash: money(cash), bank: money(balances.bank) }) }}</p>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="paying = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="pf.processing || !(Number(pf.amount) > 0)" data-test="px-pay-confirm">{{ t('px_pay_confirm') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="voiding || cancelling" class="no-print" @close="close">
        <form class="mdl" novalidate @submit.prevent="submitReason">
            <div class="mh"><h3>{{ cancelling ? t('px_cancel_title', { number: bill.number }) : t('px_void_title', { number: voiding.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="close"><Icon name="x" /></button></div>
            <div class="mc"><p class="mute mb">{{ cancelling ? t('px_cancel_text') : t('px_void_text') }}</p><div class="fld"><label>{{ cancelling ? t('px_cancel_reason') : t('px_void_reason') }}</label><input v-model="reason" class="inp" required data-test="px-reason"></div>
                <FieldError of="reason" data-test="px-reason-error" /></div>
            <div class="mf"><button class="btn line" type="button" @click="close">{{ t('back') }}</button><button class="btn red" type="submit" :disabled="!reason.trim()" data-test="px-reason-confirm">{{ cancelling ? t('px_cancel_confirm') : t('px_void_confirm') }}</button></div>
        </form>
    </Modal>
</template>
