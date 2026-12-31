<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// A commission statement: the invoices behind what the doctor earned in one run. Printable.
const props = defineProps({ s: Object, cancel_problem: String, clinic: Object, currency: String, can_manage: Boolean, can_invoices: Boolean, can_cancel: { type: Boolean, default: true } });
const { t, tt, pn } = useT();

const asking = ref(false);
const reason = ref('');
const cancel = () => router.post(`/commissions/${props.s.id}/cancel`, { reason: reason.value }, { preserveScroll: true });
const print = () => window.print();
const period = () => (props.s.period_start ? t('dc_stmt_period', { from: props.s.period_start, to: props.s.period_end }) : t('dc_stmt_first', { to: props.s.period_end }));
</script>

<template>
    <Head :title="`${t('dc_stmt_title')} ${s.number}`" />
    <PageHeader class="no-print" :title="s.number" :subtitle="`${s.doctor.name} · ${period()}`">
        <Link :href="`/doctors/${s.doctor.id}`" class="btn ghost">{{ s.doctor.name }}</Link>
        <button v-if="can_manage && can_cancel && s.status === 'accrued' && !cancel_problem" type="button" class="btn line" data-act="ask-cancel" @click="asking = !asking">{{ t('dc_cancel_btn') }}</button>
        <button type="button" class="btn" data-act="print" @click="print"><Icon name="print" size="sm" />{{ t('dc_stmt_print') }}</button>
    </PageHeader>

    <div v-if="asking" class="card no-print" style="margin-bottom:16px" data-cancel-form>
        <div class="row" style="gap:8px"><input v-model="reason" class="inp" name="reason" :placeholder="t('dc_cancel_reason')" :aria-label="t('dc_cancel_reason')">
            <button type="button" class="btn" data-act="cancel" :disabled="!reason.trim()" @click="cancel">{{ t('dc_cancel_confirm') }}</button></div><FieldError of="reason" />
    </div>
    <div v-if="can_manage && can_cancel && s.status === 'accrued' && cancel_problem" class="note no-print" style="margin-bottom:16px" data-cancel-problem><Icon name="info" size="sm" /><span>{{ cancel_problem }}</span></div>

    <div class="paper">
        <div class="hd">
            <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b><div v-if="clinic.phone" class="small" dir="ltr">{{ clinic.phone }}</div></div>
            <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t('dc_stmt_title') }}</div>
                <b style="font-size:18px" dir="ltr">{{ s.number }}</b><div class="small">{{ period() }}</div>
                <div v-if="s.status === 'cancelled'" class="small b neg">{{ t('dc_status_cancelled') }}<template v-if="s.cancel_reason"> · {{ s.cancel_reason }}</template></div></div>
        </div>

        <div class="small" style="margin-top:6px"><b>{{ s.doctor.name }}</b></div>

        <div class="tw-paper"><table style="margin-top:18px">
            <thead><tr><th>{{ t('dc_col_invoice') }}</th><th>{{ t('dc_col_patient') }}</th><th class="num">{{ t('dc_col_collected') }}</th><th class="num">{{ t('dc_col_earn') }}</th></tr></thead>
            <tbody>
                <tr v-for="l in s.lines" :key="l.id" data-line>
                    <td dir="ltr"><component :is="can_invoices && l.can_open !== false ? Link : 'span'" :href="can_invoices && l.can_open !== false ? `/invoices/${l.invoice_id}` : undefined" class="b">{{ l.number || l.invoice_id }}</component><div class="xs" style="color:#52627C">{{ l.date }}</div></td>
                    <td>{{ pn(l.patient) }}</td>
                    <td class="num" dir="ltr">{{ !l.base && l.commission > 0 ? '—' : money(l.base) }}</td>
                    <td class="num" dir="ltr"><b>{{ money(l.commission) }}</b></td>
                </tr>
                <tr class="tot"><td colspan="3"><b>{{ t('dc_total') }} ({{ currency }})</b></td><td class="num" dir="ltr"><b data-total>{{ money(s.total) }}</b></td></tr>
            </tbody>
        </table></div>
        <div class="small" style="margin-top:20px;color:#52627C">{{ t('dc_stmt_note') }}</div>
    </div>
</template>
