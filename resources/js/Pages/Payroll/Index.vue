<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// Payroll: the months, preparing a new one, and the clinic's pay rules.
const props = defineProps({ runs: Array, rules: Object, suggest: String, this_month: String, currency: String, can_prepare: Boolean, can_rules: Boolean });
const { t } = useT();

const month = ref(props.suggest);
const prepare = () => router.post('/payroll', { month: month.value }, { preserveScroll: true });

const r = reactive({ ...props.rules });
const num = (v) => (v === '' ? null : Number(v));
const saveRules = () => router.put('/payroll/rules', {
    employee_percent: num(r.employee_percent), employer_percent: num(r.employer_percent), divisor: num(r.divisor),
    hours_per_day: num(r.hours_per_day), overtime_multiplier: num(r.overtime_multiplier), deduct_late: !!r.deduct_late,
}, { preserveScroll: true });
const BADGE = { draft: 'warn', posted: 'ok', cancelled: 'mute' };
</script>

<template>
    <Head :title="t('pr_title')" />
    <PageHeader :title="t('pr_title')" :subtitle="t('pr_sub')" />

    <Card v-if="can_prepare" :title="t('pr_prepare')" acc="blue" style="margin-bottom:16px" data-card="prepare">
        <div class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
            <div class="fld"><label>{{ t('pr_prepare_month') }}</label><input v-model="month" class="inp" name="month" type="month" :max="this_month" dir="ltr"><FieldError of="month" /></div>
            <button type="button" class="btn" data-act="prepare" :disabled="!month" @click="prepare"><Icon name="plus" size="sm" />{{ t('pr_prepare') }}</button>
        </div>
        <div class="hint" style="margin-top:8px">{{ t('pr_prepare_hint') }}</div>
    </Card>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('pr_col_month') }}</th><th class="num">{{ t('pr_col_people') }}</th><th class="num">{{ t('pr_col_gross') }}</th><th class="num">{{ t('pr_col_net') }}</th>
                <th class="num">{{ t('pr_col_cost') }}</th><th class="num">{{ t('pr_col_paid') }}</th><th>{{ t('pr_col_status') }}</th><th></th>
            </tr></thead>
            <tbody>
                <tr v-for="x in runs" :key="x.id" data-run :class="{ 'is-off': x.status === 'cancelled' }">
                    <td><b dir="ltr">{{ x.month }}</b><div class="xs mute" dir="ltr">{{ x.number }}</div></td>
                    <td class="num" dir="ltr">{{ x.people }}</td>
                    <td class="num" dir="ltr">{{ money(x.gross) }}</td>
                    <td class="num" dir="ltr"><b>{{ money(x.net) }}</b></td>
                    <td class="num" dir="ltr">{{ money(x.employer_cost) }}</td>
                    <td class="num" dir="ltr">{{ money(x.paid) }}</td>
                    <td><span class="bd nodot" :class="BADGE[x.status]">{{ t('pr_status_' + x.status) }}</span></td>
                    <td class="num"><Link :href="`/payroll/${x.id}`" class="btn soft sm">{{ t('pr_open') }}</Link></td>
                </tr>
                <tr v-if="!runs.length"><td colspan="8" class="mute" style="text-align:center;padding:32px">{{ t('pr_none') }}</td></tr>
            </tbody>
        </table>
    </div>

    <Card :title="t('pr_rules_title')" acc="violet" style="margin-top:16px" data-card="rules">
        <div class="hint" style="margin-bottom:10px">{{ t('pr_rules_hint') }}</div>
        <div class="form">
            <div class="fld"><label>{{ t('pr_r_emp') }}</label><input v-model="r.employee_percent" class="inp" name="employee_percent" type="number" min="0" max="50" step="0.01" dir="ltr" :disabled="!can_rules"><FieldError of="employee_percent" /></div>
            <div class="fld"><label>{{ t('pr_r_empr') }}</label><input v-model="r.employer_percent" class="inp" name="employer_percent" type="number" min="0" max="50" step="0.01" dir="ltr" :disabled="!can_rules"><FieldError of="employer_percent" /></div>
            <div class="fld"><label>{{ t('pr_r_divisor') }}</label><input v-model="r.divisor" class="inp" name="divisor" type="number" min="20" max="31" dir="ltr" :disabled="!can_rules"><FieldError of="divisor" /></div>
            <div class="fld"><label>{{ t('pr_r_hours') }}</label><input v-model="r.hours_per_day" class="inp" name="hours_per_day" type="number" min="1" max="24" step="0.5" dir="ltr" :disabled="!can_rules"><FieldError of="hours_per_day" /></div>
            <div class="fld"><label>{{ t('pr_r_ot') }}</label><input v-model="r.overtime_multiplier" class="inp" name="overtime_multiplier" type="number" min="1" max="5" step="0.05" dir="ltr" :disabled="!can_rules"><FieldError of="overtime_multiplier" /></div>
            <div class="fld"><label>{{ t('pr_r_late') }}</label>
                <button type="button" class="sw" :class="{ on: r.deduct_late }" role="switch" :aria-checked="r.deduct_late" :aria-label="t('pr_r_late')" data-act="toggle-late" :disabled="!can_rules" @click="r.deduct_late = !r.deduct_late"></button></div>
        </div>
        <button v-if="can_rules" type="button" class="btn" style="margin-top:12px" data-act="save-rules" @click="saveRules"><Icon name="check" size="sm" />{{ t('pr_r_save') }}</button>
    </Card>
</template>
