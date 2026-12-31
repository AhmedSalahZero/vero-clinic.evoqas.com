<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// One asset: what it is worth, what has been charged, and selling or scrapping it.
const props = defineProps({ a: Object, history: Array, book_today: Number, funding: Object, today: String, currency: String, locked: Boolean, can_cancel: { type: Boolean, default: true },
    cash_branches: { type: Array, default: () => [] }, cash_branch: Number });
const { t, nm } = useT();

const active = computed(() => props.a.status === 'active');

const d = reactive({ method: 'sold', date: props.today, proceeds: '', proceeds_to: 'cash', note: '', cash_branch_id: props.cash_branch ?? '' });
const cashInto = computed(() => props.cash_branches.length > 0 && d.method === 'sold' && Number(d.proceeds) > 0 && d.proceeds_to === 'cash');      // it is shared: whose cash takes the money
const dispose = () => router.post(`/assets/${props.a.id}/dispose`, {
    method: d.method, date: d.date, proceeds: d.method !== 'sold' ? 0 : d.proceeds === '' ? null : Number(d.proceeds), proceeds_to: d.method === 'sold' && Number(d.proceeds) > 0 ? d.proceeds_to : null, note: d.note || null,
    ...(cashInto.value ? { cash_branch_id: d.cash_branch_id } : {}),
}, { preserveScroll: true });

// ── the loan's repayments ───────────────────────────────────────────
const pay = reactive({ paid_from: 'bank', paid_on: props.today, cash_branch_id: props.funding?.loan?.cash_branch ?? '' });
const loanDue = computed(() => (props.funding?.loan?.installments ?? []).some((i) => i.status !== 'paid'));
const cashOfWhich = computed(() => loanDue.value && props.funding.loan.cash_branches?.length > 0 && pay.paid_from === 'cash');
const payInstallment = (i) => router.post(`/loan-installments/${i.id}/pay`, { paid_from: pay.paid_from, paid_on: pay.paid_on, ...(cashOfWhich.value ? { cash_branch_id: pay.cash_branch_id } : {}) }, { preserveScroll: true });
const voiding = ref(null);
const voidReason = ref('');
const askVoid = (i) => { voiding.value = voiding.value === i.id ? null : i.id; voidReason.value = ''; };
const submitVoid = (i) => router.post(`/loan-installments/${i.id}/void`, { reason: voidReason.value }, { preserveScroll: true, onSuccess: () => { voiding.value = null; voidReason.value = ''; } });
const planStatus = (r) => (r.remaining <= 0.004 ? 'paid' : r.paid > 0.004 ? 'part' : 'due');
const PLAN_BADGE = { paid: 'ok', part: 'warn', due: 'mute' };

const removing = ref(false);
const reason = ref('');
const remove = () => router.post(`/assets/${props.a.id}/cancel`, { reason: reason.value });
</script>

<template>
    <Head :title="`${nm(a)} — ${t('fa_title')}`" />
    <PageHeader :title="nm(a)" :subtitle="`${a.code} · ${t('fa_cat_' + a.category)}`">
        <Link href="/assets" class="btn line"><Icon name="chevd" size="sm" />{{ t('fa_back') }}</Link>
        <Link v-if="active" :href="`/assets/${a.id}/edit`" class="btn line" data-act="edit"><Icon name="edit" size="sm" />{{ t('fa_edit') }}</Link>
    </PageHeader>

    <div v-if="!active" class="note" style="margin-bottom:16px" data-disposed><Icon name="info" size="sm" />
        <span>{{ t('fa_disposed_note', { date: a.disposed_on }) }} · {{ t('fa_d_' + a.disposal_method) }}<template v-if="a.disposal_proceeds"> · {{ t('fa_disposed_proceeds', { amount: money(a.disposal_proceeds) }) }}</template></span></div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('fa_card_value')" acc="green" data-card="value">
                <dl class="kv">
                    <dt>{{ t('fa_k_cost') }}</dt><dd dir="ltr">{{ money(a.cost) }} {{ currency }}</dd>
                    <dt>{{ t('fa_k_salvage') }}</dt><dd dir="ltr">{{ money(a.salvage_value) }}</dd>
                    <dt>{{ t('fa_k_depreciable') }}</dt><dd dir="ltr">{{ money(a.depreciable) }}</dd>
                    <dt>{{ t('fa_k_acc') }}</dt><dd dir="ltr" data-acc>{{ money(a.accumulated) }}</dd>
                    <dt>{{ t('fa_k_book') }}</dt><dd dir="ltr"><b data-book>{{ money(a.book_value) }}</b></dd>
                    <dt>{{ t('fa_k_monthly') }}</dt><dd dir="ltr">{{ money(a.monthly) }}</dd>
                    <dt>{{ t('fa_k_life') }}</dt><dd>{{ t('fa_years', { n: a.life_years }) }}</dd>
                    <dt>{{ t('fa_k_start') }}</dt><dd dir="ltr">{{ a.start_month }}</dd>
                    <dt>{{ t('fa_k_purchased') }}</dt><dd dir="ltr">{{ a.purchase_date }}</dd>
                    <dt>{{ t('fa_k_branch') }}</dt><dd>{{ a.branch ? nm(a.branch) : t('fa_shared') }}</dd>
                    <dt v-if="a.serial_no">{{ t('fa_k_serial') }}</dt><dd v-if="a.serial_no" dir="ltr">{{ a.serial_no }}</dd>
                    <dt v-if="a.paid_from">{{ t('fa_k_paid') }}</dt><dd v-if="a.paid_from">{{ t('fa_paid_' + a.paid_from) }}</dd>
                </dl>
                <div v-if="a.notes" class="small mute" style="margin-top:10px;white-space:pre-wrap">{{ a.notes }}</div>
            </Card>

            <Card v-if="a.source === 'purchase'" :title="t('fa_card_funding')" acc="violet" data-card="funding">
                <dl class="kv">
                    <dt>{{ t('fa_k_down') }}</dt><dd dir="ltr" data-down>{{ money(funding.down_payment) }}<template v-if="a.paid_from"> · {{ t('fa_paid_' + a.paid_from) }}</template></dd>
                </dl>

                <div v-if="funding.bill" style="margin-top:12px" data-bill>
                    <div class="row small"><b>{{ t('fa_k_supplier') }}: {{ nm(funding.bill.supplier || {}) }}</b><span class="sp"></span>
                        <Link v-if="funding.bill.can_open !== false" :href="`/bills/${funding.bill.id}`" class="btn line xs" data-act="open-bill">{{ t('fa_bill_open') }} <span dir="ltr">{{ funding.bill.number }}</span></Link><span v-else dir="ltr">{{ funding.bill.number }}</span></div>
                    <div class="tw"><table class="tbl dense" style="margin-top:6px"><tbody>
                        <tr v-for="(r, i) in funding.bill.plan" :key="r.id" data-plan-row>
                            <td class="mute" dir="ltr">#{{ i + 1 }} · {{ r.due_date }}</td><td class="num" dir="ltr">{{ money(r.amount) }}</td>
                            <td><span class="bd nodot" :class="PLAN_BADGE[planStatus(r)]" :data-plan-status="planStatus(r)">{{ t('fa_plan_status_' + planStatus(r)) }}</span></td>
                        </tr>
                        <tr class="tot"><td>{{ t('fa_k_balance') }}</td><td class="num" dir="ltr" data-bill-balance>{{ money(funding.bill.balance) }}</td><td></td></tr>
                    </tbody></table></div>
                    <div class="hint" style="margin-top:6px">{{ t('fa_plan_pay_hint') }}</div>
                </div>

                <div v-if="funding.loan" style="margin-top:12px" data-loan>
                    <div class="row small"><b dir="ltr">{{ t('fa_loan_card', { code: funding.loan.code }) }}</b> · {{ funding.loan.lender }}<span class="sp"></span>
                        <span v-if="funding.loan.status === 'closed'" class="bd ok nodot">{{ t('fa_loan_status_closed') }}</span>
                        <span v-else class="small" dir="ltr" data-outstanding>{{ t('fa_loan_outstanding') }}: <b>{{ money(funding.loan.outstanding) }}</b></span></div>
                    <div v-if="loanDue && funding.loan.status !== 'cancelled' && funding.loan.can_pay !== false" class="row" style="gap:8px;margin:8px 0">
                        <select v-model="pay.paid_from" class="inp" name="paid_from" :aria-label="t('px_pay_from')" style="max-width:130px"><option value="cash">{{ t('fa_paid_cash') }}</option><option value="bank">{{ t('fa_paid_bank') }}</option></select>
                        <input v-model="pay.paid_on" class="inp" name="paid_on" :aria-label="t('px_pay_date')" type="date" :max="today" dir="ltr" style="max-width:170px"></div>
                    <div v-if="cashOfWhich" class="fld" style="margin-bottom:8px"><label>{{ t('px_f_cash_branch') }}</label><select v-model="pay.cash_branch_id" class="inp" name="loan_cash_branch_id" style="max-width:310px"><option v-for="b in funding.loan.cash_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                    <FieldError of="paid_from" /><FieldError of="paid_on" />
                    <div class="tw"><table class="tbl dense"><tbody>
                        <template v-for="i in funding.loan.installments" :key="i.id">
                            <tr data-installment :class="{ 'is-off': i.status === 'paid' }">
                                <td class="mute" dir="ltr">#{{ i.sequence }} · {{ i.due_date }}</td>
                                <td class="num" dir="ltr">{{ money(i.principal) }}<div class="xs mute">{{ t('fa_loan_interest') }} {{ money(i.interest) }}</div></td>
                                <td class="num" style="white-space:nowrap">
                                    <span v-if="i.status === 'paid'" class="bd ok nodot">{{ t('fa_loan_paid_on', { date: i.paid_on }) }}</span>
                                    <button v-if="i.status === 'paid' && funding.loan.can_pay !== false && i.can_void !== false" type="button" class="btn ghost xs" data-act="void-installment" @click="askVoid(i)">{{ t('fa_loan_void') }}</button>
                                    <button v-else-if="i.status !== 'paid' && funding.loan.can_pay !== false" type="button" class="btn soft xs" data-act="pay-installment" @click="payInstallment(i)">{{ t('fa_loan_pay') }}</button>
                                </td>
                            </tr>
                            <tr v-if="voiding === i.id" data-void-form><td colspan="3"><div class="row" style="gap:8px"><input v-model="voidReason" class="inp" name="reason" :placeholder="t('fa_loan_void_reason')" :aria-label="t('fa_loan_void_reason')">
                                <button type="button" class="btn sm" data-act="void-confirm" :disabled="!voidReason.trim()" @click="submitVoid(i)">{{ t('fa_loan_void_confirm') }}</button></div><FieldError of="reason" /></td></tr>
                        </template>
                    </tbody></table></div>
                </div>
            </Card>

            <Card :title="t('fa_history')" acc="blue" pad0>
                <div class="tw"><table class="tbl dense"><tbody>
                    <tr v-for="h in history" :key="h.id" data-history><td class="mute" dir="ltr">{{ t('fa_dep_months', { from: h.from, to: h.to }) }}</td><td class="mute xs" dir="ltr">{{ h.run }}</td><td class="num" dir="ltr">{{ money(h.amount) }}</td></tr>
                    <tr v-if="!history.length"><td class="mute" style="text-align:center;padding:20px">{{ t('fa_history_none') }}</td></tr>
                </tbody></table></div>
            </Card>
        </div>

        <div class="col" style="gap:16px">
            <Card v-if="active" :title="t('fa_dispose_title')" acc="amber" data-card="dispose">
                <div class="hint" style="margin-bottom:8px" data-book-now>{{ t('fa_d_book_now', { amount: money(book_today) }) }}</div>
                <div class="form" style="grid-template-columns:1fr">
                    <div class="fld"><label>{{ t('fa_d_method') }}</label>
                        <div class="chips"><button type="button" class="chip" :class="{ on: d.method === 'sold' }" data-method="sold" @click="d.method = 'sold'">{{ t('fa_d_sold') }}</button>
                            <button type="button" class="chip" :class="{ on: d.method === 'scrapped' }" data-method="scrapped" @click="d.method = 'scrapped'">{{ t('fa_d_scrapped') }}</button></div><FieldError of="method" /></div>
                    <div class="fld"><label>{{ t('fa_d_date') }}</label><input v-model="d.date" class="inp" name="date" type="date" :min="a.purchase_date" :max="today" dir="ltr"><FieldError of="date" /></div>
                    <template v-if="d.method === 'sold'">
                        <div class="fld"><label>{{ t('fa_d_proceeds') }} ({{ currency }})</label><input v-model="d.proceeds" class="inp" name="proceeds" type="number" min="0" step="0.01" dir="ltr"><FieldError of="proceeds" /></div>
                        <div v-if="Number(d.proceeds) > 0" class="fld"><label>{{ t('fa_d_to') }}</label><select v-model="d.proceeds_to" class="inp" name="proceeds_to"><option value="cash">{{ t('fa_paid_cash') }}</option><option value="bank">{{ t('fa_paid_bank') }}</option></select><FieldError of="proceeds_to" /></div>
                        <div v-if="cashInto" class="fld"><label>{{ t('fa_d_cash_branch') }}</label><select v-model="d.cash_branch_id" class="inp" name="cash_branch_id"><option v-for="b in cash_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                    </template>
                    <div class="fld"><label>{{ t('fa_d_note') }}</label><input v-model="d.note" class="inp" name="note"><FieldError of="note" /></div>
                    <div class="hint">{{ t('fa_d_hint') }}</div>
                    <button type="button" class="btn" data-act="dispose" @click="dispose"><Icon name="check" size="sm" />{{ t('fa_d_btn') }}</button>
                </div>
            </Card>

            <Card v-if="active && !locked && can_cancel" :title="t('fa_cancel_title')" acc="red" data-card="remove">
                <div class="hint" style="margin-bottom:8px">{{ t('fa_cancel_hint') }}</div>
                <button v-if="!removing" type="button" class="btn line" data-act="ask-remove" @click="removing = true">{{ t('fa_cancel_btn') }}</button>
                <div v-else class="row" style="gap:8px"><input v-model="reason" class="inp" name="reason" :placeholder="t('fa_cancel_reason')" :aria-label="t('fa_cancel_reason')">
                    <button type="button" class="btn sm" data-act="remove" :disabled="!reason.trim()" @click="remove">{{ t('fa_cancel_confirm') }}</button></div>
                <FieldError of="reason" />
            </Card>
        </div>
    </div>
</template>
