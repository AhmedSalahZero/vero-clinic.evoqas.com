<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Tile from '@/Components/Tile.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// One payroll month: check and adjust it, put it in the books, pay the salaries, print the payslips.
const props = defineProps({ run: Object, lines: Array, departments: Array, payments: Array, today: String, currency: String, can_prepare: Boolean, can_post: Boolean, cash_branches: { type: Array, default: () => [] }, cash_branch: Number });     // cash_branches: only while somebody without a branch is not paid yet
const { t, nm, pn } = useT();

const draft = computed(() => props.run.status === 'draft');
const posted = computed(() => props.run.status === 'posted');
const BADGE = { draft: 'warn', posted: 'ok', cancelled: 'mute' };

// ── adjusting one person (draft only) ───────────────────────────────
const editing = ref(null);
const adj = reactive({ bonus: '', other_deduction: '', income_tax: '', note: '', excluded: false });
const open = (l) => {
    editing.value = l;
    Object.assign(adj, { bonus: l.bonus || '', other_deduction: l.other_deduction || '', income_tax: l.tax_edited ? l.income_tax : '', note: l.note ?? '', excluded: l.excluded });
};
const saveLine = () => router.put(`/payroll/${props.run.id}/lines/${editing.value.id}`, {
    bonus: adj.bonus === '' ? 0 : Number(adj.bonus), other_deduction: adj.other_deduction === '' ? 0 : Number(adj.other_deduction),
    income_tax: adj.income_tax === '' ? null : Number(adj.income_tax), note: adj.note || null, excluded: adj.excluded,
}, { preserveScroll: true, onSuccess: () => { editing.value = null; } });

const recalc = () => router.post(`/payroll/${props.run.id}/recalculate`, {}, { preserveScroll: true });
const post = () => router.post(`/payroll/${props.run.id}/post`, {}, { preserveScroll: true });

// ── cancelling the month ────────────────────────────────────────────
const cancelling = ref(false);
const reason = ref('');
const cancel = () => router.post(`/payroll/${props.run.id}/cancel`, { reason: reason.value }, { preserveScroll: true, onSuccess: () => { cancelling.value = false; reason.value = ''; } });

// ── paying ──────────────────────────────────────────────────────────
const pay = reactive({ paid_from: 'cash', paid_on: props.today, reference: '', cash_branch_id: props.cash_branch ?? '' });
const cashOfWhich = computed(() => props.cash_branches.length > 0 && pay.paid_from === 'cash');
const paid = () => ({ paid_from: pay.paid_from, paid_on: pay.paid_on, reference: pay.reference || null, ...(cashOfWhich.value ? { cash_branch_id: pay.cash_branch_id } : {}) });
const owed = computed(() => props.lines.reduce((a, l) => a + (l.excluded ? 0 : l.remaining), 0));
const payAll = () => router.post(`/payroll/${props.run.id}/pay`, paid(), { preserveScroll: true });
const payOne = (l) => router.post(`/payroll/${props.run.id}/pay`, { ...paid(), line_ids: [l.id] }, { preserveScroll: true });

const voiding = ref(null);
const voidReason = ref('');
const askVoid = (p) => { voiding.value = voiding.value === p.id ? null : p.id; voidReason.value = ''; };
const submitVoid = (p) => router.post(`/payroll-payments/${p.id}/void`, { reason: voidReason.value }, { preserveScroll: true, onSuccess: () => { voiding.value = null; voidReason.value = ''; } });

const KEEP = 'position:sticky;inset-inline-end:0;border-inline-start:1px solid var(--line)';       // the last column stays in sight on a narrow screen
const lessDays = (l) => l.employed_days < l.month_days;
const absence = (l) => l.absence_deduction + l.late_deduction;
const deductions = (l) => l.fixed_deductions + l.other_deduction;
const paidTotal = computed(() => props.lines.reduce((a, l) => a + l.paid_amount, 0));
</script>

<template>
    <Head :title="t('pr_month_title', { month: run.month })" />
    <PageHeader :title="t('pr_month_title', { month: run.month })" :subtitle="run.number">
        <Link href="/payroll" class="btn line"><Icon name="chevd" size="sm" />{{ t('pr_back') }}</Link>
        <Link v-if="posted && can_prepare" :href="`/payroll/${run.id}/slips`" class="btn line" data-act="slips"><Icon name="print" size="sm" />{{ t('pr_slips') }}</Link>
        <button v-if="draft && can_prepare" type="button" class="btn line" data-act="recalc" :title="t('pr_recalc_hint')" @click="recalc"><Icon name="refresh" size="sm" />{{ t('pr_recalc') }}</button>
        <button v-if="draft && can_post" type="button" class="btn" data-act="post" :title="t('pr_post_hint')" @click="post"><Icon name="check" size="sm" />{{ t('pr_post') }}</button>
        <button v-if="(draft || posted) && can_post" type="button" class="btn line" data-act="ask-cancel" @click="cancelling = !cancelling">{{ t('pr_cancel_btn') }}</button>
    </PageHeader>

    <div class="row" style="gap:10px;margin-bottom:12px"><span class="bd nodot" :class="BADGE[run.status]" data-status>{{ t('pr_status_' + run.status) }}</span>
        <span class="small mute">{{ t('pr_rules_used', { e: run.rules.employee_percent, r: run.rules.employer_percent, d: run.rules.divisor }) }}</span></div>
    <div v-if="draft && can_post" class="hint" style="margin-bottom:12px">{{ t('pr_post_hint') }}</div>
    <div v-if="run.status === 'cancelled'" class="note" style="margin-bottom:12px" data-cancelled><Icon name="info" size="sm" /><span>{{ t('pr_cancelled_note') }} {{ run.cancel_reason }}</span></div>

    <div v-if="cancelling" class="card" style="margin-bottom:16px" data-cancel-form>
        <div class="row" style="gap:8px"><input v-model="reason" class="inp" name="reason" :placeholder="t('pr_cancel_reason')" :aria-label="t('pr_cancel_reason')">
            <button type="button" class="btn" data-act="cancel" :disabled="!reason.trim()" @click="cancel">{{ t('pr_cancel_confirm') }}</button></div><FieldError of="reason" />
    </div>

    <div class="tiles">
        <Tile :label="t('pr_t_gross')" :value="money(run.gross)" icon="briefcase" color="blue" :note="currency" />
        <Tile :label="t('pr_t_net')" :value="money(run.net)" icon="wallet" color="green" :note="currency" />
        <Tile :label="t('pr_t_cost')" :value="money(run.employer_cost)" icon="chart" color="violet" :note="currency" />
        <Tile :label="t('pr_t_paid')" :value="money(paidTotal)" icon="cash" color="teal" :note="currency" />
    </div>

    <div v-if="editing" class="card" style="margin-bottom:16px;--acc:var(--blue)" data-editor>
        <div class="ch"><h3>{{ t('pr_adjust') }} — {{ pn(editing) }}</h3></div>
        <div class="form">
            <div class="fld"><label>{{ t('pr_adj_bonus') }}</label><input v-model="adj.bonus" class="inp" name="bonus" type="number" min="0" step="0.01" dir="ltr"><FieldError of="bonus" /></div>
            <div class="fld"><label>{{ t('pr_adj_ded') }}</label><input v-model="adj.other_deduction" class="inp" name="other_deduction" type="number" min="0" step="0.01" dir="ltr"><FieldError of="other_deduction" /></div>
            <div class="fld"><label>{{ t('pr_adj_tax') }}</label><input v-model="adj.income_tax" class="inp" name="income_tax" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('pr_adj_tax_hint') }}</div><FieldError of="income_tax" /></div>
            <div class="fld"><label>{{ t('pr_adj_note') }}</label><input v-model="adj.note" class="inp" name="note"><FieldError of="note" /></div>
        </div>
        <label class="row" style="gap:8px;margin-top:10px"><input v-model="adj.excluded" type="checkbox" name="excluded"> {{ t('pr_adj_left_out') }}</label>
        <div class="row" style="gap:8px;margin-top:10px"><button type="button" class="btn" data-act="save-line" @click="saveLine">{{ t('pr_adj_save') }}</button>
            <button type="button" class="btn ghost" data-act="close-editor" @click="editing = null">{{ t('pr_adj_close') }}</button></div>
    </div>

    <div class="tw">
        <table class="tbl dense fit">
            <thead><tr>
                <th>{{ t('pr_c_employee') }}</th><th class="num">{{ t('pr_c_basic') }}</th><th class="num">{{ t('pr_c_allow') }}</th><th class="num">{{ t('pr_c_ot') }}</th><th class="num">{{ t('pr_c_bonus') }}</th>
                <th class="num">{{ t('pr_c_abs') }}</th><th class="num">{{ t('pr_c_gross') }}</th><th class="num">{{ t('pr_c_ins') }}</th><th class="num">{{ t('pr_c_tax') }}</th><th class="num">{{ t('pr_c_ded') }}</th>
                <th class="num" :style="KEEP" style="z-index:2">{{ t('pr_c_net') }}</th>
            </tr></thead>
            <tbody>
                <tr v-for="l in lines" :key="l.id" data-line :class="{ 'is-off': l.excluded }">
                    <td style="min-width:150px"><span class="b">{{ pn(l) }}</span> <span class="xs mute" dir="ltr">{{ l.code }}</span>
                        <div class="xs mute"><span v-if="l.excluded" class="bd mute nodot">{{ t('pr_left_out') }}</span>
                            <span v-if="lessDays(l)" data-part> {{ t('pr_part_month', { d: l.employed_days, m: l.month_days }) }}</span>
                            <span v-if="l.absent_days"> · {{ t('pr_days_absent', { n: l.absent_days }) }}</span><span v-if="l.unpaid_days"> · {{ t('pr_days_unpaid', { n: l.unpaid_days }) }}</span>
                            <span v-if="l.note"> · {{ l.note }}</span></div></td>
                    <td class="num" dir="ltr">{{ money(l.basic) }}</td><td class="num" dir="ltr">{{ money(l.allowances) }}</td><td class="num" dir="ltr">{{ money(l.overtime_pay) }}</td><td class="num" dir="ltr">{{ money(l.bonus) }}</td>
                    <td class="num" dir="ltr">{{ money(absence(l)) }}</td><td class="num" dir="ltr"><b>{{ money(l.gross) }}</b></td>
                    <td class="num" dir="ltr">{{ money(l.employee_insurance) }}</td><td class="num" dir="ltr">{{ money(l.income_tax) }}</td><td class="num" dir="ltr">{{ money(deductions(l)) }}</td>
                    <td class="num keep" :style="KEEP" style="white-space:nowrap;background:var(--card)">
                        <div dir="ltr"><b data-net :class="{ neg: l.net < 0 }">{{ money(l.net) }}</b></div>
                        <div v-if="posted" class="xs mute" data-paid>{{ t('pr_c_paid') }} <bdi>{{ money(l.paid_amount) }}</bdi></div>
                        <button v-if="draft && can_prepare" type="button" class="btn ghost xs" data-act="adjust" @click="open(l)">{{ t('pr_adjust') }}</button>
                        <button v-if="posted && can_post && l.remaining > 0" type="button" class="btn soft xs" data-act="pay-one" @click="payOne(l)">{{ t('pr_pay_one') }}</button>
                        <Link v-if="posted && can_prepare && !l.excluded" :href="`/payroll/${run.id}/slips?line=${l.id}`" class="btn ghost xs" data-act="slip">{{ t('pr_slip_one') }}</Link>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>

    <div class="grid g-21" style="margin-top:16px">
        <div class="col" style="gap:16px;min-width:0">
            <Card v-if="posted && can_post" :title="t('pr_pay_title')" acc="green" data-card="pay">
                <div v-if="owed > 0.004" class="form">
                    <div class="fld"><label>{{ t('pr_pay_from') }}</label><select v-model="pay.paid_from" class="inp" name="paid_from"><option value="cash">{{ t('pr_cash') }}</option><option value="bank">{{ t('pr_bank') }}</option></select><FieldError of="paid_from" /></div>
                    <div v-if="cashOfWhich" class="fld"><label>{{ t('pr_cash_branch') }}</label><select v-model="pay.cash_branch_id" class="inp" name="cash_branch_id"><option v-for="b in cash_branches" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                    <div class="fld"><label>{{ t('pr_pay_date') }}</label><input v-model="pay.paid_on" class="inp" name="paid_on" type="date" :min="run.entry_date" :max="today" dir="ltr"><FieldError of="paid_on" /></div>
                    <div class="fld"><label>{{ t('pr_pay_ref') }}</label><input v-model="pay.reference" class="inp" name="reference"><FieldError of="reference" /></div>
                </div>
                <div v-if="owed > 0.004" class="row" style="gap:10px;margin-top:10px"><button type="button" class="btn" data-act="pay-all" @click="payAll"><Icon name="cash" size="sm" />{{ t('pr_pay_all') }}</button>
                    <span class="small mute" dir="ltr">{{ t('pr_pay_left', { amount: money(owed) }) }}</span></div>
                <div v-else class="mute small">{{ t('pr_pay_done') }}</div>
            </Card>

            <Card v-if="payments.length" :title="t('pr_payments')" acc="blue" pad0>
                <div class="tw"><table class="tbl dense"><tbody>
                    <template v-for="p in payments" :key="p.id">
                        <tr data-payment :class="{ 'is-off': p.status === 'voided' }">
                            <td><span class="b" dir="ltr">{{ p.number }}</span><div class="xs mute" dir="ltr">{{ p.paid_on }} · {{ t(p.paid_from === 'cash' ? 'pr_cash_label' : 'pr_bank_label') }}<template v-if="p.reference"> · <bdi>{{ p.reference }}</bdi></template></div></td>
                            <td class="num" dir="ltr">{{ money(p.amount) }}</td>
                            <td class="num"><span v-if="p.status === 'voided'" class="bd mute nodot">{{ t('pr_status_cancelled') }}</span>
                                <button v-else-if="can_post" type="button" class="btn ghost xs" data-act="void" @click="askVoid(p)">{{ t('pr_void') }}</button></td>
                        </tr>
                        <tr v-if="voiding === p.id" data-void-form><td colspan="3"><div class="row" style="gap:8px"><input v-model="voidReason" class="inp" name="reason" :placeholder="t('pr_void_reason')" :aria-label="t('pr_void_reason')">
                            <button type="button" class="btn sm" data-act="void-confirm" :disabled="!voidReason.trim()" @click="submitVoid(p)">{{ t('pr_void_confirm') }}</button></div><FieldError of="reason" /></td></tr>
                    </template>
                </tbody></table></div>
            </Card>
        </div>

        <Card :title="t('pr_dept_title')" acc="violet" data-card="departments">
            <div v-for="d in departments" :key="d.department" class="row small" data-dept style="padding:5px 0">
                <span>{{ t('em_dep_' + d.department) }} <span class="mute">({{ d.people }})</span></span><span class="sp"></span><b dir="ltr">{{ money(d.cost) }}</b>
            </div>
        </Card>
    </div>
</template>
