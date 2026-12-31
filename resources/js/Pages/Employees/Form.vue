<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// Add or change a member of staff.
const props = defineProps({ e: Object, departments: Array, branch_list: Array, logins: Array, default_branch: Number, default_annual: Number, currency: String, today: String });
const { t, nm } = useT();

const editing = !!props.e;
const many = props.branch_list.length > 1;                             // a clinic with one branch: everybody is in it
const form = useForm({
    name: props.e?.name ?? '', name_ar: props.e?.name_ar ?? '', job_title: props.e?.job_title ?? '', job_title_ar: props.e?.job_title_ar ?? '',
    department: props.e?.department ?? 'medical', phone: props.e?.phone ?? '', national_id: props.e?.national_id ?? '', branch_id: (props.e ? props.e.branch_id ?? (many ? '' : props.branch_list[0]?.id) : props.default_branch) ?? '',
    user_id: props.e?.user_id ?? '', join_date: props.e?.join_date ?? props.today, basic_salary: props.e?.basic_salary ?? '', annual_leave_days: props.e?.annual_leave_days ?? '', notes: props.e?.notes ?? '',
    insured: !!props.e?.insured, insurance_salary: props.e?.insurance_salary ?? '', monthly_income_tax: props.e?.monthly_income_tax ?? '',
    allowances: (props.e?.allowances ?? []).map((a) => ({ ...a, name_ar: a.name_ar ?? '' })), deductions: (props.e?.deductions ?? []).map((a) => ({ ...a, name_ar: a.name_ar ?? '' })),
});
const addItem = (kind) => form[kind].push({ name: '', name_ar: '', amount: '' });
const dropItem = (kind, i) => form[kind].splice(i, 1);
const cleanItems = (rows) => rows.filter((r) => r.name.trim() || r.name_ar.trim() || r.amount !== '').map((r) => ({ name: r.name.trim() || null, name_ar: r.name_ar.trim() || null, amount: r.amount === '' ? null : Number(r.amount) }));
form.transform((d) => ({
    ...d, branch_id: d.branch_id || null, user_id: d.user_id || null, annual_leave_days: d.annual_leave_days === '' ? null : Number(d.annual_leave_days), basic_salary: d.basic_salary === '' ? null : Number(d.basic_salary),
    insured: !!d.insured, insurance_salary: d.insurance_salary === '' ? null : Number(d.insurance_salary), monthly_income_tax: d.monthly_income_tax === '' ? 0 : Number(d.monthly_income_tax),
    allowances: cleanItems(d.allowances), deductions: cleanItems(d.deductions),
}));
const submit = () => (editing ? form.patch(`/employees/${props.e.id}`, { preserveScroll: true }) : form.post('/employees', { preserveScroll: true }));
const err = (k) => form.errors[k];
</script>

<template>
    <Head :title="editing ? t('em_form_edit') : t('em_form_new')" />
    <PageHeader :title="editing ? t('em_form_edit') : t('em_form_new')" :subtitle="t('em_form_sub')">
        <Link :href="editing ? `/employees/${e.id}` : '/employees'" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="col" style="gap:16px;max-width:900px" novalidate @submit.prevent="submit">
        <Card :title="editing ? t('em_form_edit') : t('em_form_new')" acc="blue">
            <div class="form">
                <div class="fld"><label>{{ t('em_l_name') }}</label><input v-model="form.name" class="inp" name="name" required><div v-if="err('name')" class="err">{{ err('name') }}</div></div>
                <div class="fld"><label>{{ t('em_l_name_ar') }}</label><input v-model="form.name_ar" class="inp" name="name_ar" dir="rtl"><FieldError of="name_ar" /></div>
                <div class="fld"><label>{{ t('em_l_job') }}</label><input v-model="form.job_title" class="inp" name="job_title" required><div v-if="err('job_title')" class="err">{{ err('job_title') }}</div></div>
                <div class="fld"><label>{{ t('em_l_job_ar') }}</label><input v-model="form.job_title_ar" class="inp" name="job_title_ar" dir="rtl"><FieldError of="job_title_ar" /></div>
                <div class="fld"><label>{{ t('em_l_dept') }}</label>
                    <select v-model="form.department" class="inp" name="department"><option v-for="d in departments" :key="d" :value="d">{{ t('em_dep_' + d) }}</option></select><FieldError of="department" /></div>
                <div class="fld"><label>{{ t('em_l_branch') }}</label>
                    <select v-model="form.branch_id" class="inp" name="branch_id"><option v-if="many" value="">—</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                <div class="fld"><label>{{ t('em_l_phone') }}</label><input v-model="form.phone" class="inp" name="phone" dir="ltr"><FieldError of="phone" /></div>
                <div class="fld"><label>{{ t('em_l_nid') }}</label><input v-model="form.national_id" class="inp" name="national_id" dir="ltr"><FieldError of="national_id" /></div>
                <div class="fld"><label>{{ t('em_l_join') }}</label><input v-model="form.join_date" class="inp" name="join_date" type="date" dir="ltr" required><div v-if="err('join_date')" class="err">{{ err('join_date') }}</div></div>
                <div class="fld"><label>{{ t('em_l_salary') }} ({{ currency }})</label><input v-model="form.basic_salary" class="inp" name="basic_salary" type="number" min="0" step="0.01" dir="ltr" required>
                    <div class="hint">{{ t('em_h_salary') }}</div><div v-if="err('basic_salary')" class="err">{{ err('basic_salary') }}</div></div>
                <div class="fld"><label>{{ t('em_l_leave') }}</label><input v-model="form.annual_leave_days" class="inp" name="annual_leave_days" type="number" min="0" max="60" dir="ltr"><div class="hint">{{ t('em_h_leave', { n: default_annual }) }}</div><FieldError of="annual_leave_days" /></div>
                <div class="fld"><label>{{ t('em_l_login') }}</label>
                    <select v-model="form.user_id" class="inp" name="user_id"><option value="">{{ t('em_login_none') }}</option><option v-for="u in logins" :key="u.id" :value="u.id">{{ u.name }} — {{ u.email }}</option></select>
                    <div class="hint">{{ t('em_h_login') }}</div><div v-if="err('user_id')" class="err">{{ err('user_id') }}</div></div>
                <div class="fld" style="grid-column:1/-1"><label>{{ t('em_l_notes') }}</label><textarea v-model="form.notes" class="inp" name="notes" rows="3"></textarea><FieldError of="notes" /></div>
            </div>
        </Card>
        <Card :title="t('em_card_pay')" acc="green" data-card="pay-details">
            <div class="form">
                <div class="fld"><label>{{ t('em_l_insured') }}</label>
                    <button type="button" class="sw" :class="{ on: form.insured }" role="switch" :aria-checked="form.insured" :aria-label="t('em_l_insured')" data-act="toggle-insured" @click="form.insured = !form.insured"></button></div>
                <div v-if="form.insured" class="fld"><label>{{ t('em_l_ins_salary') }} ({{ currency }})</label><input v-model="form.insurance_salary" class="inp" name="insurance_salary" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('em_h_ins_salary') }}</div><FieldError of="insurance_salary" /></div>
                <div class="fld"><label>{{ t('em_l_tax') }} ({{ currency }})</label><input v-model="form.monthly_income_tax" class="inp" name="monthly_income_tax" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('em_h_tax') }}</div><FieldError of="monthly_income_tax" /></div>
            </div>
            <div v-for="kind in ['allowances', 'deductions']" :key="kind" class="fld" style="margin-top:14px">
                <label>{{ t(kind === 'allowances' ? 'em_l_allowances' : 'em_l_deductions') }}</label>
                <div v-for="(row, i) in form[kind]" :key="i" class="row" :data-item="kind" style="gap:8px;margin-bottom:6px;flex-wrap:wrap">
                    <input v-model="row.name" class="inp" name="item_name" :placeholder="t('em_pay_name')" :aria-label="t('em_pay_name')" style="flex:1 1 160px">
                    <input v-model="row.name_ar" class="inp" name="item_name_ar" dir="rtl" :placeholder="t('em_pay_name_ar')" :aria-label="t('em_pay_name_ar')" style="flex:1 1 160px">
                    <input v-model="row.amount" class="inp" name="item_amount" type="number" min="0" step="0.01" :placeholder="t('em_pay_amount')" :aria-label="t('em_pay_amount')" dir="ltr" style="max-width:140px">
                    <button type="button" class="btn ghost xs" :data-act="`drop-${kind}`" @click="dropItem(kind, i)">{{ t('em_pay_remove') }}</button>
                </div>
                <button type="button" class="btn line sm" :data-act="`add-${kind}`" style="align-self:flex-start" @click="addItem(kind)"><Icon name="plus" size="sm" />{{ t('em_pay_add') }}</button><FieldError :of="kind" />
            </div>
        </Card>
        <div><button class="btn" type="submit" data-act="save" :disabled="form.processing"><Icon name="check" size="sm" />{{ t('em_save') }}</button></div>
    </form>
</template>
