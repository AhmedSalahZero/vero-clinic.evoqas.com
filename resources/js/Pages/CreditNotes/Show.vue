<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

defineProps({ note: Object, lines: Array, invoice: Object, patient: Object, main_currency: String, clinic: Object });
const { t, tt, nm, pn } = useT();
const print = () => window.print();
</script>

<template>
    <Head :title="`${t('cn_title')} ${note.number}`" />
    <PageHeader class="no-print" :title="note.number" :subtitle="`${pn(patient)} · ${note.date}`">
        <Link v-if="invoice.can_open !== false" :href="`/invoices/${invoice.id}`" class="btn ghost">{{ invoice.number }}</Link>
        <button type="button" class="btn" @click="print"><Icon name="print" size="sm" />{{ t('cn_print') }}</button>
    </PageHeader>

    <div class="paper">
        <div class="hd">
            <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b>
                <div v-if="clinic.tax_number" class="small">{{ t('inv_tax_no') }}: <span dir="ltr">{{ clinic.tax_number }}</span></div></div>
            <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t('cn_title') }}</div>
                <b style="font-size:18px" dir="ltr">{{ note.number }}</b><div class="small" dir="ltr">{{ note.date }}</div></div>
        </div>
        <div class="small" style="margin-top:14px;display:flex;gap:30px;flex-wrap:wrap">
            <div>{{ t('inv_bill_to') }}<br><b>{{ pn(patient) }}</b><br><span dir="ltr">{{ patient.code }}</span></div>
            <div>{{ t('cn_for') }}<br><b dir="ltr">{{ invoice.number }}</b></div>
            <div>{{ t('cn_reason') }}<br><b>{{ note.reason }}</b></div>
        </div>
        <div class="tw-paper"><table class="mt">
            <thead><tr><th>{{ t('inv_service') }}</th><th class="num">{{ t('inv_qty') }}</th><th class="num">{{ t('inv_amount') }}</th></tr></thead>
            <tbody><tr v-for="(l, i) in lines" :key="i"><td>{{ nm(l) }}</td><td class="num">{{ l.quantity }}</td><td class="num" dir="ltr">{{ money(l.amount - l.discount + l.vat) }}</td></tr></tbody>
        </table></div>
        <div class="tots" dir="ltr">
            <div><span>{{ t('inv_subtotal') }}</span><span>{{ money(note.subtotal) }}</span></div>
            <div v-if="note.discount > 0"><span>{{ t('inv_discount_row') }}</span><span>− {{ money(note.discount) }}</span></div>
            <div v-if="note.vat > 0"><span>{{ t('inv_vat_plain') }}</span><span>{{ money(note.vat) }}</span></div>
            <div class="total"><span>{{ t('cn_total') }}</span><span>{{ money(note.total) }} {{ main_currency }}</span></div>
            <div v-if="note.insurer_total > 0"><span>{{ t('inv_patient_share') }}</span><span>{{ money(note.patient_total) }}</span></div>
            <div v-if="note.insurer_total > 0"><span>{{ t('inv_insurer_short') }}</span><span>{{ money(note.insurer_total) }}</span></div>
            <div v-if="note.refund_amount > 0"><span>{{ t('cn_settle_' + (note.settlement === 'credit' ? 'credit' : note.settlement === 'bank' ? 'bank' : 'cash')) }}</span><span>{{ money(note.refund_amount) }}</span></div>
        </div>
        <div class="small" style="margin-top:26px;text-align:center">{{ t('inv_thanks') }}</div>
    </div>
</template>
