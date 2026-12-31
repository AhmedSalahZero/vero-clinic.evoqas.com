<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// The payslips of a month (all, or one person's): one per page when printed.
const props = defineProps({ run: Object, slips: Array, clinic: Object, currency: String });
const { t, tt, nm, pn } = useT();
const print = () => window.print();
const totalDeductions = (s) => s.employee_insurance + s.income_tax + s.fixed_deductions + s.other_deduction;
</script>

<template>
    <Head :title="`${t('pr_slip_title')} ${run.month}`" />
    <PageHeader class="no-print" :title="t('pr_slip_title')" :subtitle="`${run.month} · ${run.number}`">
        <Link :href="`/payroll/${run.id}`" class="btn ghost">{{ t('pr_back') }}</Link>
        <button type="button" class="btn" data-act="print" @click="print"><Icon name="print" size="sm" />{{ t('dc_stmt_print') }}</button>
    </PageHeader>

    <div v-for="s in slips" :key="s.id" class="paper" data-slip style="page-break-after:always;margin-bottom:24px">
        <div class="hd">
            <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b><div v-if="clinic.phone" class="small" dir="ltr">{{ clinic.phone }}</div></div>
            <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t('pr_slip_title') }}</div><b style="font-size:18px" dir="ltr">{{ run.month }}</b></div>
        </div>
        <div class="small" style="margin-top:8px"><b>{{ pn(s) }}</b> · <span dir="ltr">{{ s.code }}</span><span v-if="s.job_title"> · {{ nm(s, 'job_title') }}</span></div>

        <div class="tw-paper"><table style="margin-top:16px">
            <thead><tr><th>{{ t('pr_slip_earnings') }}</th><th class="num">{{ currency }}</th></tr></thead>
            <tbody>
                <tr><td>{{ t('pr_slip_basic') }}</td><td class="num" dir="ltr">{{ money(s.basic) }}</td></tr>
                <tr v-for="(a, i) in s.items.allowances" :key="i"><td>{{ nm(a) }}</td><td class="num" dir="ltr">{{ money(a.earned ? a.amount : a.amount * s.employed_days / s.month_days) }}</td></tr>
                <tr v-if="s.overtime_pay"><td>{{ t('pr_slip_ot') }}</td><td class="num" dir="ltr">{{ money(s.overtime_pay) }}</td></tr>
                <tr v-if="s.bonus"><td>{{ t('pr_slip_bonus') }}</td><td class="num" dir="ltr">{{ money(s.bonus) }}</td></tr>
                <tr v-if="s.absence_deduction"><td>− {{ t('pr_slip_absence') }}</td><td class="num" dir="ltr">{{ money(s.absence_deduction) }}</td></tr>
                <tr v-if="s.late_deduction"><td>− {{ t('pr_slip_late') }}</td><td class="num" dir="ltr">{{ money(s.late_deduction) }}</td></tr>
                <tr class="tot"><td><b>{{ t('pr_slip_gross') }}</b></td><td class="num" dir="ltr"><b data-gross>{{ money(s.gross) }}</b></td></tr>
            </tbody>
        </table></div>

        <div class="tw-paper"><table style="margin-top:12px">
            <thead><tr><th>{{ t('pr_slip_deductions') }}</th><th class="num">{{ currency }}</th></tr></thead>
            <tbody>
                <tr v-if="s.employee_insurance"><td>{{ t('pr_slip_ins') }}</td><td class="num" dir="ltr">{{ money(s.employee_insurance) }}</td></tr>
                <tr v-if="s.income_tax"><td>{{ t('pr_slip_tax') }}</td><td class="num" dir="ltr">{{ money(s.income_tax) }}</td></tr>
                <tr v-for="d in s.items.deductions" :key="d.name"><td>{{ nm(d) }}</td><td class="num" dir="ltr">{{ money(d.amount) }}</td></tr>
                <tr v-if="s.other_deduction"><td>{{ t('pr_slip_other') }}<span v-if="s.note"> — {{ s.note }}</span></td><td class="num" dir="ltr">{{ money(s.other_deduction) }}</td></tr>
                <tr class="tot"><td><b>{{ t('pr_slip_total_ded') }}</b></td><td class="num" dir="ltr"><b>{{ money(totalDeductions(s)) }}</b></td></tr>
            </tbody>
        </table></div>

        <div class="row" style="margin-top:16px;font-size:18px"><b>{{ t('pr_slip_net') }}</b><span class="sp"></span><b dir="ltr" data-net>{{ money(s.net) }} {{ currency }}</b></div>
        <div class="small" style="margin-top:36px">{{ t('pr_slip_sign') }}: ____________________</div>
    </div>
</template>
