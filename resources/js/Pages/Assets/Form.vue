<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { addMonths, equalLoanRows, equalPlanRows, loanSum, planAmounts } from '@/lib/funding';

// Register an asset (bought now — paid at once, on credit with a payment plan, or through a bank loan — or already owned) or change one.
const props = defineProps({ a: Object, locked: Boolean, categories: Array, branch_list: Array, suppliers: Array, today: String, this_month: String, currency: String, pinned: { type: Number, default: null }, cash_branch: Number });   // pinned: the only branch this person records for
const { t, nm } = useT();

const editing = !!props.a;
const nextMonthOf = (date) => addMonths(`${(date || props.today).slice(0, 7)}-01`, 1).slice(0, 7);

const form = useForm({
    name: props.a?.name ?? '', name_ar: props.a?.name_ar ?? '', category: props.a?.category ?? 'medical', serial_no: props.a?.serial_no ?? '', notes: props.a?.notes ?? '', branch_id: props.a ? (props.a.branch_id ?? '') : (props.pinned ?? ''),
    purchase_date: props.a?.purchase_date ?? props.today, cost: props.a?.cost ?? '', salvage_value: props.a?.salvage_value ?? '', source: props.a?.source ?? 'purchase', opening_accumulated: props.a?.opening_accumulated ?? '',
    life_years: props.a ? props.a.life_years : '', start_month: props.a?.start_month ?? nextMonthOf(props.today), paid_from: props.a?.paid_from ?? 'cash',
    cash_branch_id: props.cash_branch ?? '', funding: 'paid', down_payment: '', supplier_id: '', lender: '',
});

// depreciation starts the month AFTER the purchase, until the person chooses another month
const startTouched = ref(editing);
watch(() => form.purchase_date, (d) => { if (!startTouched.value && d) form.start_month = nextMonthOf(d); });
watch(() => form.source, (s) => { if (!startTouched.value) form.start_month = s === 'opening' ? props.this_month : nextMonthOf(form.purchase_date); });

// shared by the branches, but the cash leaves one of them
const cashOfWhich = computed(() => !editing && props.branch_list.length > 1 && form.branch_id === '' && form.source === 'purchase' && form.paid_from === 'cash' && (form.funding === 'paid' || Number(form.down_payment) > 0));

const plan = reactive([]);                         // rows of the payment plan: { mode: 'percent' | 'amount', value, due_date }
const loanRows = reactive([]);                     // rows of the loan: { due_date, principal, interest }
const equal = reactive({ count: 3, every: 1, unit: 'months', first: nextMonthOf(props.today) + '-01' });
const eqLoan = reactive({ count: 12, every: 1, interest: '', first: nextMonthOf(props.today) + '-01' });

const opening = computed(() => form.source === 'opening');
const costLocked = computed(() => editing && props.a.source === 'purchase');
const termsLocked = computed(() => editing && props.locked);
const financed = computed(() => (form.funding === 'paid' ? 0 : Math.max(0, Math.round(((Number(form.cost) || 0) - (Number(form.down_payment) || 0)) * 100) / 100)));
const planCheck = computed(() => planAmounts(financed.value, plan));
const loanCheck = computed(() => loanSum(financed.value, loanRows));

const addPlanRow = () => plan.push({ mode: 'percent', value: '', due_date: equal.first });
const dropPlanRow = (i) => plan.splice(i, 1);
const fillPlan = () => { plan.splice(0, plan.length, ...equalPlanRows(financed.value, equal.count, equal.first, equal.unit, Number(equal.every) || 1)); };
const addLoanRow = () => loanRows.push({ due_date: eqLoan.first, principal: '', interest: '' });
const dropLoanRow = (i) => loanRows.splice(i, 1);
const fillLoan = () => { loanRows.splice(0, loanRows.length, ...equalLoanRows(financed.value, Number(eqLoan.interest) || 0, eqLoan.count, eqLoan.first, Number(eqLoan.every) || 1)); };

form.transform((d) => {
    const credit = d.source === 'purchase' && d.funding === 'credit';
    const loan = d.source === 'purchase' && d.funding === 'loan';
    const down = d.funding === 'paid' ? 0 : Number(d.down_payment) || 0;

    return {
        ...d, branch_id: d.branch_id || null, cash_branch_id: cashOfWhich.value ? d.cash_branch_id : null, cost: d.cost === '' ? null : Number(d.cost), salvage_value: d.salvage_value === '' ? 0 : Number(d.salvage_value),
        opening_accumulated: d.source === 'opening' && d.opening_accumulated !== '' ? Number(d.opening_accumulated) : 0, life_years: d.life_years === '' ? null : Number(d.life_years),
        paid_from: d.source === 'purchase' && (d.funding === 'paid' || down > 0) ? d.paid_from : null, start_month: d.start_month || null,
        funding: d.source === 'purchase' ? d.funding : 'paid', down_payment: down, supplier_id: credit && d.supplier_id ? Number(d.supplier_id) : null,
        plan: credit ? plan.map((r) => ({ mode: r.mode, value: Number(r.value), due_date: r.due_date })) : [], lender: loan ? d.lender : null,
        loan_rows: loan ? loanRows.map((r) => ({ due_date: r.due_date, principal: Number(r.principal), interest: Number(r.interest) || 0 })) : [],
    };
});

const submit = () => (editing ? form.patch(`/assets/${props.a.id}`, { preserveScroll: true }) : form.post('/assets', { preserveScroll: true }));
const err = (k) => form.errors[k];
</script>

<template>
    <Head :title="editing ? t('fa_form_edit') : t('fa_form_new')" />
    <PageHeader :title="editing ? t('fa_form_edit') : t('fa_form_new')" :subtitle="t('fa_form_sub')">
        <Link :href="editing ? `/assets/${a.id}` : '/assets'" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="col" style="gap:16px;max-width:900px" novalidate @submit.prevent="submit">
        <Card :title="editing ? t('fa_form_edit') : t('fa_form_new')" acc="blue">
            <div class="form">
                <div class="fld"><label>{{ t('fa_l_name') }}</label><input v-model="form.name" class="inp" name="name" required><div v-if="err('name')" class="err">{{ err('name') }}</div></div>
                <div class="fld"><label>{{ t('fa_l_name_ar') }}</label><input v-model="form.name_ar" class="inp" name="name_ar" dir="rtl"></div>
                <div class="fld"><label>{{ t('fa_l_category') }}</label><select v-model="form.category" class="inp" name="category" :disabled="costLocked"><option v-for="c in categories" :key="c" :value="c">{{ t('fa_cat_' + c) }}</option></select></div>
                <div class="fld"><label>{{ t('fa_l_branch') }}</label><select v-model="form.branch_id" class="inp" name="branch_id"><option v-if="!pinned || (a && a.branch_id === null)" value="">{{ t('fa_shared') }}</option><option v-for="b in (a && a.branch_id === null && pinned ? [] : branch_list)" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                <div class="fld"><label>{{ t('fa_l_serial') }}</label><input v-model="form.serial_no" class="inp" name="serial_no" dir="ltr"></div>
                <div class="fld"><label>{{ t('fa_l_date') }}</label><input v-model="form.purchase_date" class="inp" name="purchase_date" type="date" dir="ltr" :disabled="costLocked || (termsLocked && !opening)"><div v-if="err('purchase_date')" class="err">{{ err('purchase_date') }}</div></div>
            </div>
        </Card>

        <Card :title="t('fa_l_cost')" acc="green">
            <div class="form">
                <div v-if="!editing" class="fld" style="grid-column:1/-1"><label>{{ t('fa_l_source') }}</label>
                    <div class="chips"><button type="button" class="chip" :class="{ on: form.source === 'purchase' }" data-source="purchase" @click="form.source = 'purchase'">{{ t('fa_src_purchase') }}</button>
                        <button type="button" class="chip" :class="{ on: form.source === 'opening' }" data-source="opening" @click="form.source = 'opening'">{{ t('fa_src_opening') }}</button></div></div>
                <div class="fld"><label>{{ t('fa_l_cost') }} ({{ currency }})</label><input v-model="form.cost" class="inp" name="cost" type="number" min="0" step="0.01" dir="ltr" :disabled="costLocked || termsLocked"><div v-if="err('cost')" class="err">{{ err('cost') }}</div></div>
                <div v-if="opening" class="fld"><label>{{ t('fa_l_opening') }} ({{ currency }})</label><input v-model="form.opening_accumulated" class="inp" name="opening_accumulated" type="number" min="0" step="0.01" dir="ltr" :disabled="termsLocked"><div class="hint">{{ t('fa_h_opening') }}</div></div>
                <div class="fld"><label>{{ t('fa_l_salvage') }} ({{ currency }})</label><input v-model="form.salvage_value" class="inp" name="salvage_value" type="number" min="0" step="0.01" dir="ltr" :disabled="termsLocked"><div class="hint">{{ t('fa_h_salvage') }}</div><div v-if="err('salvage_value')" class="err">{{ err('salvage_value') }}</div></div>
                <div class="fld"><label>{{ t('fa_l_life') }}</label><input v-model="form.life_years" class="inp" name="life_years" type="number" min="0.5" max="60" step="0.5" dir="ltr" :disabled="termsLocked"><div v-if="err('life_years')" class="err">{{ err('life_years') }}</div></div>
                <div class="fld"><label>{{ t('fa_l_start') }}</label><input v-model="form.start_month" class="inp" name="start_month" type="month" dir="ltr" :disabled="termsLocked" @input="startTouched = true"><div class="hint">{{ t('fa_h_start') }}</div><FieldError of="start_month" /></div>
                <div class="fld" style="grid-column:1/-1"><label>{{ t('fa_l_notes') }}</label><textarea v-model="form.notes" class="inp" name="notes" rows="2"></textarea></div>
            </div>
            <div v-if="termsLocked" class="note" style="margin-top:10px" data-locked><Icon name="info" size="sm" /><span>{{ t('fa_locked_note') }}</span></div>
            <div v-else-if="costLocked" class="note" style="margin-top:10px" data-locked><Icon name="info" size="sm" /><span>{{ t('fa_cost_note') }}</span></div>
        </Card>

        <!-- how a new purchase is paid for -->
        <Card v-if="!editing && !opening" :title="t('fa_l_funding')" acc="violet" data-card="funding">
            <div class="chips" style="margin-bottom:12px">
                <button type="button" class="chip" :class="{ on: form.funding === 'paid' }" data-funding="paid" @click="form.funding = 'paid'">{{ t('fa_f_paid') }}</button>
                <button type="button" class="chip" :class="{ on: form.funding === 'credit' }" data-funding="credit" @click="form.funding = 'credit'">{{ t('fa_f_credit') }}</button>
                <button type="button" class="chip" :class="{ on: form.funding === 'loan' }" data-funding="loan" @click="form.funding = 'loan'">{{ t('fa_f_loan') }}</button>
            </div>

            <div class="form">
                <div v-if="form.funding !== 'paid'" class="fld"><label>{{ t('fa_l_down') }} ({{ currency }})</label><input v-model="form.down_payment" class="inp" name="down_payment" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('fa_h_down') }}</div><div v-if="err('down_payment')" class="err">{{ err('down_payment') }}</div></div>
                <div v-if="form.funding === 'paid' || Number(form.down_payment) > 0" class="fld"><label>{{ t('fa_l_paid') }}</label>
                    <select v-model="form.paid_from" class="inp" name="paid_from"><option value="cash">{{ t('fa_paid_cash') }}</option><option value="bank">{{ t('fa_paid_bank') }}</option><option value="owner">{{ t('fa_paid_owner') }}</option></select><div v-if="err('paid_from')" class="err">{{ err('paid_from') }}</div></div>
                <div v-if="cashOfWhich" class="fld"><label>{{ t('px_f_cash_branch') }}</label>
                    <select v-model="form.cash_branch_id" class="inp" name="cash_branch_id"><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><div v-if="err('cash_branch_id')" class="err">{{ err('cash_branch_id') }}</div></div>
            </div>

            <!-- on credit: a payment plan -->
            <div v-if="form.funding === 'credit'" style="margin-top:14px" data-plan-card>
                <div class="form"><div class="fld"><label>{{ t('fa_l_supplier') }}</label>
                    <select v-model="form.supplier_id" class="inp" name="supplier_id"><option value="">{{ t('fa_supplier_pick') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ nm(s) }}</option></select>
                    <div v-if="!suppliers.length" class="hint" data-no-suppliers>{{ t('fa_supplier_none') }}</div><div v-if="err('supplier_id')" class="err">{{ err('supplier_id') }}</div></div></div>

                <h4 style="margin:14px 0 4px">{{ t('fa_plan_title') }}</h4>
                <div class="hint" style="margin-bottom:8px">{{ t('fa_plan_hint') }}</div>
                <div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px" data-equal>
                    <div class="fld"><label>{{ t('fa_plan_count') }}</label><input v-model="equal.count" class="inp" name="eq_count" type="number" min="1" max="36" dir="ltr" style="max-width:90px"></div>
                    <div class="fld"><label>{{ t('fa_plan_every') }}</label><input v-model="equal.every" class="inp" name="eq_every" type="number" min="1" dir="ltr" style="max-width:80px"></div>
                    <div class="fld"><label>&nbsp;</label><select v-model="equal.unit" class="inp" name="eq_unit"><option value="months">{{ t('fa_plan_months') }}</option><option value="days">{{ t('fa_plan_days') }}</option></select></div>
                    <div class="fld"><label>{{ t('fa_plan_first') }}</label><input v-model="equal.first" class="inp" name="eq_first" type="date" dir="ltr"></div>
                    <button type="button" class="btn line sm" data-act="fill-plan" :disabled="financed <= 0" @click="fillPlan">{{ t('fa_plan_fill') }}</button>
                </div>
                <div v-for="(r, i) in plan" :key="i" class="row" data-plan-row style="gap:8px;margin-bottom:6px">
                    <select v-model="r.mode" class="inp" name="plan_mode" :aria-label="`${t('fa_plan_percent')} / ${t('fa_plan_amount')}`" style="max-width:150px"><option value="percent">{{ t('fa_plan_percent') }}</option><option value="amount">{{ t('fa_plan_amount') }}</option></select>
                    <input v-model="r.value" class="inp" name="plan_value" type="number" min="0" step="0.01" :placeholder="t('fa_plan_value')" :aria-label="t('fa_plan_value')" dir="ltr" style="max-width:120px">
                    <input v-model="r.due_date" class="inp" name="plan_due" type="date" :aria-label="t('fa_plan_due')" dir="ltr" style="max-width:170px">
                    <button type="button" class="btn ghost xs" data-act="drop-plan" @click="dropPlanRow(i)">{{ t('fa_plan_remove') }}</button>
                </div>
                <button type="button" class="btn line sm" data-act="add-plan" @click="addPlanRow"><Icon name="plus" size="sm" />{{ t('fa_plan_add') }}</button>
                <div class="note" :class="planCheck.problem ? 'bad' : ''" style="margin-top:10px" data-plan-check>
                    <Icon :name="planCheck.problem ? 'alert' : 'check'" size="sm" />
                    <span v-if="!planCheck.problem">{{ t('fa_plan_ok') }} {{ t('fa_plan_credit') }}: <b dir="ltr">{{ money(financed) }}</b></span>
                    <span v-else>{{ t('fa_plan_credit') }}: <b dir="ltr">{{ money(financed) }}</b> · {{ t('fa_plan_sum_label') }}: <b dir="ltr">{{ money(planCheck.sum) }}</b> · {{ t('fa_plan_diff_label') }}: <b dir="ltr">{{ money(planCheck.diff) }}</b></span>
                </div>
                <FieldError of="plan" />
            </div>

            <!-- through a bank loan: a repayment schedule -->
            <div v-if="form.funding === 'loan'" style="margin-top:14px" data-loan-card>
                <h4 style="margin:0 0 4px">{{ t('fa_loan_title') }}</h4>
                <div class="form"><div class="fld"><label>{{ t('fa_l_lender') }}</label><input v-model="form.lender" class="inp" name="lender"><div v-if="err('lender')" class="err">{{ err('lender') }}</div></div>
                    <div class="fld"><label>{{ t('fa_loan_amount') }}</label><div class="inp" dir="ltr" data-financed style="display:flex;align-items:center">{{ money(financed) }} {{ currency }}</div></div></div>
                <div class="hint" style="margin:8px 0">{{ t('fa_loan_hint') }}</div>
                <div class="row" style="gap:8px;flex-wrap:wrap;align-items:flex-end;margin-bottom:10px" data-equal-loan>
                    <div class="fld"><label>{{ t('fa_loan_count') }}</label><input v-model="eqLoan.count" class="inp" name="lq_count" type="number" min="1" max="120" dir="ltr" style="max-width:90px"></div>
                    <div class="fld"><label>{{ t('fa_loan_every') }}</label><input v-model="eqLoan.every" class="inp" name="lq_every" type="number" min="1" dir="ltr" style="max-width:80px"></div>
                    <div class="fld"><label>{{ t('fa_loan_total_interest') }}</label><input v-model="eqLoan.interest" class="inp" name="lq_interest" type="number" min="0" step="0.01" dir="ltr" style="max-width:130px"></div>
                    <div class="fld"><label>{{ t('fa_loan_first') }}</label><input v-model="eqLoan.first" class="inp" name="lq_first" type="date" dir="ltr"></div>
                    <button type="button" class="btn line sm" data-act="fill-loan" :disabled="financed <= 0" @click="fillLoan">{{ t('fa_plan_fill') }}</button>
                </div>
                <div v-for="(r, i) in loanRows" :key="i" class="row" data-loan-row style="gap:8px;margin-bottom:6px">
                    <input v-model="r.due_date" class="inp" name="loan_due" type="date" :aria-label="t('fa_plan_due')" dir="ltr" style="max-width:170px">
                    <input v-model="r.principal" class="inp" name="loan_principal" type="number" min="0" step="0.01" :placeholder="t('fa_loan_principal')" :aria-label="t('fa_loan_principal')" dir="ltr" style="max-width:150px">
                    <input v-model="r.interest" class="inp" name="loan_interest" type="number" min="0" step="0.01" :placeholder="t('fa_loan_interest')" :aria-label="t('fa_loan_interest')" dir="ltr" style="max-width:130px">
                    <button type="button" class="btn ghost xs" data-act="drop-loan" @click="dropLoanRow(i)">{{ t('fa_plan_remove') }}</button>
                </div>
                <button type="button" class="btn line sm" data-act="add-loan" @click="addLoanRow"><Icon name="plus" size="sm" />{{ t('fa_loan_add') }}</button>
                <div class="note" :class="loanCheck.ok ? '' : 'bad'" style="margin-top:10px" data-loan-check>
                    <Icon :name="loanCheck.ok ? 'check' : 'alert'" size="sm" />
                    <span>{{ t('fa_loan_sum_label') }}: <b dir="ltr">{{ money(loanCheck.principal) }}</b> / <b dir="ltr">{{ money(financed) }}</b> · {{ t('fa_loan_interest') }}: <b dir="ltr">{{ money(loanCheck.interest) }}</b></span>
                </div>
                <FieldError of="loan_rows" />
            </div>
        </Card>
        <div><button class="btn" type="submit" data-act="save" :disabled="form.processing"><Icon name="check" size="sm" />{{ t('fa_save') }}</button></div>
    </form>
</template>
