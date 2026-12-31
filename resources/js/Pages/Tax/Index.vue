<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({
    tab: String, month: String, vat_on: { type: Boolean, default: true }, wht_on: Boolean, currency: String, today: String, vat: Object, wht: Object, filed: Boolean,
    can_file: Boolean, can_pay: Boolean, can_reopen: Boolean, outstanding: Number, payments: Array,
    cash_branches: { type: Array, default: () => [] }, cash_branch: Number,
});
const { t, nm } = useT();

const q = (over = {}) => ({ tab: props.tab, month: props.month, ...over });
const go = (over) => router.get('/tax', q(over), { preserveScroll: true, preserveState: false, replace: true });
const shift = (n) => { const [y, m] = props.month.split('-').map(Number); const d = new Date(y, m - 1 + n, 1); go({ month: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }); };
const position = computed(() => props.vat?.position ?? 0);

const file = () => router.post('/tax/file', { month: props.month }, { preserveScroll: true });

const paying = ref(false);
const pf = useForm({ kind: props.tab, amount: '', paid_from: 'bank', paid_on: props.today, reference: '', cash_branch_id: props.cash_branch ?? '' });
const cashOfWhich = computed(() => props.cash_branches.length > 0 && pf.paid_from === 'cash');
const openPay = () => { pf.kind = props.tab; pf.amount = String(props.outstanding); paying.value = true; };
const pay = () => pf.transform(({ cash_branch_id, ...d }) => (cashOfWhich.value ? { ...d, cash_branch_id } : d)).post('/tax/payments', { preserveScroll: true, onSuccess: () => { paying.value = false; } });

const voiding = ref(null);
const vf = useForm({ reason: '' });
const askVoid = (id) => { voiding.value = id; vf.reset(); vf.clearErrors(); };
const doVoid = () => vf.post(`/tax/payments/${voiding.value}/void`, { preserveScroll: true, onSuccess: () => { voiding.value = null; vf.reset(); } });

const reopening = ref(false);
const rf = useForm({ month: props.month, reason: '' });
const reopen = () => rf.post('/tax/reopen', { preserveScroll: true, onSuccess: () => { reopening.value = false; rf.reset('reason'); } });

const err = () => pf.errors.amount || pf.errors.paid_on || pf.errors.kind;
</script>

<template>
    <Head :title="t('tx_title')" />
    <PageHeader :title="t('tx_title')" :subtitle="t('tx_sub')">
        <a v-if="tab === 'vat'" :href="`/tax/vat.xlsx?month=${month}`" class="btn line" data-test="tx-export">{{ t('tx_export') }}</a>
    </PageHeader>

    <div class="chips" style="margin-bottom:12px">
        <button v-if="vat_on" type="button" class="chip" :class="{ on: tab === 'vat' }" data-test="tx-tab-vat" @click="go({ tab: 'vat' })">{{ t('tx_tab_vat') }}</button>
        <button v-if="wht_on" type="button" class="chip" :class="{ on: tab === 'wht' }" data-test="tx-tab-wht" @click="go({ tab: 'wht' })">{{ t('tx_tab_wht') }}</button>
    </div>

    <div class="toolbar">
        <button type="button" class="btn line sm" data-test="tx-prev" :aria-label="t('tx_prev')" @click="shift(-1)">‹</button>
        <b dir="ltr" data-test="tx-month" style="min-width:90px;text-align:center">{{ month }}</b>
        <button type="button" class="btn line sm" data-test="tx-next" :aria-label="t('tx_next')" @click="shift(1)">›</button>
        <span v-if="tab === 'vat'" class="bd nodot" :class="filed ? 'ok' : 'warn'" data-test="tx-filed">{{ filed ? t('tx_filed') : t('tx_not_filed') }}</span>
    </div>

    <!-- VAT -->
    <div v-if="tab === 'vat'" class="tx-grid">
        <div class="card tx-card">
            <h3>{{ t('tx_sales') }}</h3>
            <div class="tx-r"><span>{{ t('tx_taxable_sales') }}</span><b dir="ltr" data-test="tx-taxable">{{ money(vat.taxable_sales) }}</b></div>
            <div class="tx-r"><span>{{ t('tx_exempt_sales') }}</span><b dir="ltr" data-test="tx-exempt">{{ money(vat.exempt_sales) }}</b></div>
            <div class="tx-r mute"><span>{{ t('tx_credit_notes') }}</span><b dir="ltr">{{ money(vat.credit_notes_base) }}</b></div>
        </div>
        <div class="card tx-card">
            <h3>{{ t('tx_vat') }}</h3>
            <div class="tx-r"><span>{{ t('tx_charged') }}</span><b dir="ltr" data-test="tx-charged">{{ money(vat.charged) }}</b></div>
            <div v-if="vat.given_back" class="tx-r"><span>{{ t('tx_given_back') }}</span><b dir="ltr">−{{ money(vat.given_back) }}</b></div>
            <div class="tx-r tx-sub"><span>{{ t('tx_output') }}</span><b dir="ltr" data-test="tx-output">{{ money(vat.output) }}</b></div>
            <div class="tx-r tx-sub"><span>{{ t('tx_input') }}</span><b dir="ltr" data-test="tx-input">−{{ money(vat.input) }}</b></div>
            <div class="tx-r tx-sub"><span>{{ t('tx_net') }}</span><b dir="ltr" data-test="tx-net">{{ money(vat.net) }}</b></div>
            <div v-if="vat.brought_forward" class="tx-r"><span>{{ t('tx_bf') }}</span><b dir="ltr" data-test="tx-bf">{{ money(vat.brought_forward) }}</b></div>
            <div v-if="vat.paid" class="tx-r"><span>{{ t('tx_paid_in_month') }}</span><b dir="ltr">−{{ money(vat.paid) }}</b></div>
            <div class="tx-r tx-total">
                <span data-test="tx-result-label">{{ position > 0.004 ? t('tx_to_pay') : position < -0.004 ? t('tx_carry') : t('tx_settled') }}</span>
                <b dir="ltr" data-test="tx-result">{{ money(Math.abs(position)) }} {{ currency }}</b>
            </div>
        </div>
    </div>

    <!-- Withholding -->
    <div v-else class="tx-grid">
        <div class="card tx-card">
            <h3>{{ t('tx_wht_by_us') }}</h3>
            <div class="tx-r"><span>{{ t('tx_wht_added') }}</span><b dir="ltr" data-test="tx-wht-added">{{ money(wht.withheld_by_us) }}</b></div>
            <div class="tx-r"><span>{{ t('tx_wht_paid_over') }}</span><b dir="ltr" data-test="tx-wht-paid">{{ money(wht.paid_over) }}</b></div>
            <div class="tx-r tx-total"><span>{{ t('tx_wht_we_owe') }}</span><b dir="ltr" data-test="tx-wht-owe">{{ money(wht.we_owe) }} {{ currency }}</b></div>
        </div>
        <div class="card tx-card">
            <h3>{{ t('tx_wht_from_us') }}</h3>
            <div class="tx-r"><span>{{ t('tx_wht_added_from') }}</span><b dir="ltr" data-test="tx-wht-from">{{ money(wht.withheld_from_us) }}</b></div>
            <div class="tx-r tx-total"><span>{{ t('tx_wht_to_collect') }}</span><b dir="ltr" data-test="tx-wht-collect">{{ money(wht.to_collect) }} {{ currency }}</b></div>
        </div>
    </div>

    <!-- filing -->
    <div v-if="tab === 'vat'" class="tx-acts">
        <template v-if="!filed">
            <button v-if="can_file" type="button" class="btn" data-test="tx-file" @click="file">{{ t('tx_file') }}</button>
            <span v-if="can_file" class="mute">{{ t('tx_file_help') }}</span>
        </template>
        <template v-else-if="can_reopen">
            <button v-if="!reopening" type="button" class="btn line" data-test="tx-reopen-open" @click="reopening = true">{{ t('tx_reopen') }}</button>
            <form v-else class="toolbar" @submit.prevent="reopen">
                <input v-model="rf.reason" class="inp" :placeholder="t('tx_reopen_reason')" :aria-label="t('tx_reopen_reason')" data-test="tx-reopen-reason">
                <button class="btn" type="submit" :disabled="rf.reason.trim().length < 3" data-test="tx-reopen-confirm">{{ t('tx_reopen') }}</button>
            </form>
        </template>
    </div>

    <!-- paying the tax office -->
    <div v-if="can_pay && outstanding > 0.004" class="tx-acts">
        <button v-if="!paying" type="button" class="btn" data-test="tx-pay-open" @click="openPay">{{ t('tx_pay') }} · {{ money(outstanding) }}</button>
        <form v-else class="card" style="padding:14px;width:100%" @submit.prevent="pay">
            <div class="toolbar">
                <div class="fld"><label>{{ t('tx_f_amount') }}</label><input v-model="pf.amount" class="inp" type="number" step="0.01" min="0.01" dir="ltr" data-test="tx-pay-amount"></div>
                <div class="fld"><label>{{ t('tx_f_from') }}</label>
                    <div class="chips"><button type="button" class="chip" :class="{ on: pf.paid_from === 'cash' }" data-test="tx-pay-cash" @click="pf.paid_from = 'cash'">{{ t('tx_from_cash') }}</button><button type="button" class="chip" :class="{ on: pf.paid_from === 'bank' }" data-test="tx-pay-bank" @click="pf.paid_from = 'bank'">{{ t('tx_from_bank') }}</button></div></div>
                <div v-if="cashOfWhich" class="fld"><label>{{ t('px_f_cash_branch') }}</label><select v-model="pf.cash_branch_id" class="inp" data-test="tx-pay-branch"><option v-for="b in cash_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                <div class="fld"><label>{{ t('tx_f_date') }}</label><input v-model="pf.paid_on" class="inp" type="date" :max="today" dir="ltr" data-test="tx-pay-date"></div>
                <div class="fld"><label>{{ t('tx_f_ref') }}</label><input v-model="pf.reference" class="inp" maxlength="100" data-test="tx-pay-ref"><FieldError of="reference" /></div>
                <button class="btn" type="submit" :disabled="pf.processing || !(Number(pf.amount) > 0)" data-test="tx-pay-save">{{ t('tx_pay_save') }}</button>
                <button class="btn line" type="button" @click="paying = false">{{ t('tx_cancel') }}</button>
            </div>
            <p v-if="err()" class="err" data-test="tx-pay-error">{{ err() }}</p>
        </form>
    </div>

    <h3 class="mt">{{ t('tx_payments') }}</h3>
    <div class="tw"><table class="tbl dense"><tbody>
        <tr v-for="p in payments" :key="p.id" data-test="tx-payment" :class="{ 'is-off': p.status === 'voided' }">
            <td><b dir="ltr">{{ p.number }}</b> <span v-if="p.status === 'voided'" class="bd mute nodot">{{ t('tx_voided') }}</span></td>
            <td dir="ltr">{{ p.date }}</td><td>{{ p.paid_from === 'cash' ? t('tx_from_cash') : t('tx_from_bank') }}</td><td dir="ltr">{{ p.reference }}</td>
            <td class="num" dir="ltr">{{ money(p.amount) }}</td>
            <td class="num"><button v-if="can_pay && p.status === 'posted' && p.can_void !== false" type="button" class="btn sm line" data-test="tx-void" @click="askVoid(p.id)">{{ t('tx_void') }}</button></td>
        </tr>
        <tr v-if="!payments.length"><td colspan="6" class="mute" style="text-align:center;padding:24px" data-test="tx-no-payments">{{ t('tx_no_payments') }}</td></tr>
    </tbody></table></div>

    <form v-if="voiding" class="toolbar mt" @submit.prevent="doVoid">
        <input v-model="vf.reason" class="inp" :placeholder="t('tx_void_reason')" :aria-label="t('tx_void_reason')" data-test="tx-void-reason">
        <button class="btn" type="submit" :disabled="vf.reason.trim().length < 3" data-test="tx-void-confirm">{{ t('tx_void_confirm') }}</button>
        <button class="btn line" type="button" @click="askVoid(null)">{{ t('tx_cancel') }}</button>
        <span v-if="vf.errors.reason" class="err">{{ vf.errors.reason }}</span>
    </form>
</template>

<style scoped>
.tx-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 14px; margin: 14px 0; }
.tx-card { padding: 16px 18px; }
.tx-card h3 { margin: 0 0 8px; }
.tx-r { display: flex; justify-content: space-between; gap: 12px; padding: 5px 0; }
.tx-sub { border-top: 1px solid var(--line, #ddd); font-weight: 600; }
.tx-total { border-top: 2px solid var(--line, #999); margin-top: 6px; font-size: 1.1em; font-weight: 700; }
.tx-acts { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; margin: 10px 0; }
</style>
