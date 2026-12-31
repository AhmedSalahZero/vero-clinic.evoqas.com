<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import Modal from '@/Components/Modal.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ payment: Object, patient: Object, invoice: Object, credit: Number, main_currency: String, clinic: Object });
const { t, tt, pn } = useT();
const print = () => window.print();

const voiding = ref(false);
const reason = ref('');
const sending = ref(false);
const startVoid = () => { reason.value = ''; voiding.value = true; };
const doVoid = () => sending.value || router.post(`/payments/${props.payment.id}/void`, { reason: reason.value }, {
    preserveScroll: true, onStart: () => (sending.value = true), onFinish: () => (sending.value = false), onSuccess: () => (voiding.value = false),
});
</script>

<template>
    <Head :title="`${t('py_receipt_title')} ${payment.number}`" />
    <PageHeader class="no-print" :title="payment.number" :subtitle="`${pn(patient)} · ${payment.paid_at}`">
        <Link v-if="invoice && invoice.can_open !== false" :href="`/invoices/${invoice.id}`" class="btn ghost">{{ invoice.number }}</Link>
        <button v-if="payment.can_void" type="button" class="btn line" @click="startVoid">{{ t('py_void') }}</button>
        <button type="button" class="btn" @click="print"><Icon name="print" size="sm" />{{ t('py_print_receipt') }}</button>
    </PageHeader>

    <div class="paper">
        <div class="hd">
            <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b>
                <div v-if="clinic.tax_number" class="small">{{ t('inv_tax_no') }}: <span dir="ltr">{{ clinic.tax_number }}</span></div>
                <div v-if="clinic.phone" class="small" dir="ltr">{{ clinic.phone }}</div></div>
            <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t('py_receipt_title') }}</div>
                <b style="font-size:18px" dir="ltr">{{ payment.number }}</b><div class="small" dir="ltr">{{ payment.paid_at }}</div>
                <div v-if="payment.status === 'voided'" class="small b neg">{{ t('py_voided') }}</div></div>
        </div>

        <div class="small" style="margin-top:16px;display:flex;gap:30px;flex-wrap:wrap">
            <div>{{ t('py_received_from') }}<br><b>{{ pn(patient) }}</b><br><span dir="ltr">{{ patient.code }}</span></div>
            <div v-if="invoice">{{ t('py_for_invoice') }}<br><b dir="ltr">{{ invoice.number }}</b></div>
            <div>{{ t('py_method') }}<br><b>{{ t('py_m_' + payment.method) }}</b><template v-if="payment.reference"><br><span dir="ltr">{{ payment.reference }}</span></template></div>
            <div v-if="payment.by">{{ t('py_received_by') }}<br><b>{{ payment.by }}</b><template v-if="payment.shift"><br><span dir="ltr" class="xs">{{ payment.shift }}</span></template></div>
        </div>

        <div class="tots" dir="ltr" style="margin-top:22px">
            <div><span>{{ t('py_t_' + payment.type) }}</span><span>{{ money(payment.amount) }} {{ main_currency }}</span></div>
            <div v-if="payment.amount_foreign !== null"><span>{{ t('py_amount_in', { code: payment.currency }) }} (× {{ payment.exchange_rate }})</span><span>{{ money(payment.amount_foreign) }} {{ payment.currency }}</span></div>
            <div v-if="payment.fx !== 0"><span>{{ t('py_fx') }}</span><span>{{ payment.fx > 0 ? '+' : '' }}{{ money(payment.fx) }}</span></div>
            <template v-if="invoice">
                <div><span>{{ t('inv_patient_share') }}</span><span>{{ money(invoice.patient_share) }}</span></div>
                <div><span>{{ t('py_paid') }}</span><span>{{ money(invoice.paid) }}</span></div>
                <div class="total"><span>{{ t('py_due') }}</span><span>{{ money(invoice.due) }}</span></div>
            </template>
            <div v-if="credit > 0"><span>{{ t('py_credit_left') }}</span><span>{{ money(credit) }}</span></div>
        </div>
        <div v-if="payment.void_reason" class="small" style="margin-top:14px">{{ payment.void_reason }}</div>
        <div class="small" style="margin-top:26px;text-align:center">{{ t('inv_thanks') }}</div>
    </div>

    <Modal v-if="voiding" class="no-print" @close="voiding = false">
        <form class="mdl" @submit.prevent="doVoid" novalidate>
            <div class="mh"><h3>{{ t('py_void') }} — <span dir="ltr">{{ payment.number }}</span></h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="voiding = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="fld"><label for="void-reason">{{ t('py_void_reason') }}</label><input id="void-reason" v-model="reason" class="inp" required><FieldError of="reason payment shift refused" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="voiding = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!reason.trim() || sending">{{ t('py_void_confirm') }}</button></div>
        </form>
    </Modal>
</template>
