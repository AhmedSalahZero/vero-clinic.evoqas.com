<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import PageHeader from '@/Components/PageHeader.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ supplier: Object, rows: Array, owed: Number, currency: String });
const { t, nm } = useT();

const editing = ref(false);
const sf = useForm({ name: '', name_ar: '', phone: '', tax_number: '' });
const edit = () => { for (const k of ['name', 'name_ar', 'phone', 'tax_number']) sf[k] = props.supplier[k] ?? ''; editing.value = true; };
const save = () => sf.patch(`/suppliers/${props.supplier.id}`, { preserveScroll: true, onSuccess: () => { editing.value = false; } });
</script>

<template>
    <Head :title="nm(supplier)" />
    <PageHeader :title="nm(supplier)" :subtitle="t('px_statement')"><Link href="/bills" class="btn line">{{ t('px_back_bills') }}</Link><button type="button" class="btn line" data-test="px-supplier-edit" @click="edit"><Icon name="edit" size="sm" />{{ t('edit') }}</button></PageHeader>
    <p class="mute mb" data-test="px-supplier-card">{{ t('px_s_phone') }}: <span dir="ltr">{{ supplier.phone || '—' }}</span> · {{ t('px_s_tax') }}: <span dir="ltr">{{ supplier.tax_number || '—' }}</span></p>

    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('px_col_date') }}</th><th>{{ t('px_col_no') }}</th><th class="num">{{ t('px_stmt_bill') }}</th><th class="num">{{ t('px_stmt_payment') }}</th><th class="num">{{ t('px_col_balance') }}</th></tr></thead>
        <tbody>
            <tr v-for="(r, i) in rows" :key="i" data-test="px-stmt-row">
                <td dir="ltr">{{ r.date }}</td>
                <td><Link v-if="r.id" :href="`/bills/${r.id}`" class="b" dir="ltr">{{ r.number }}</Link><span v-else dir="ltr">{{ r.number }}</span></td>
                <td class="num" dir="ltr">{{ r.debit ? money(r.debit) : '' }}</td><td class="num" dir="ltr">{{ r.credit ? money(r.credit) : '' }}</td><td class="num" dir="ltr">{{ money(r.balance) }}</td>
            </tr>
            <tr v-if="!rows.length"><td colspan="5" class="mute" style="text-align:center;padding:32px">{{ t('px_none') }}</td></tr>
            <tr><td colspan="4"><b>{{ t('px_owed_now') }}</b></td><td class="num" dir="ltr"><b data-test="px-stmt-owed">{{ money(owed) }} {{ currency }}</b></td></tr>
        </tbody>
    </table></div>

    <Modal v-if="editing" class="no-print" @close="editing = false">
        <form class="mdl" novalidate @submit.prevent="save">
            <div class="mh"><h3>{{ t('px_supplier_edit') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="editing = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('px_s_name') }}</label><input v-model="sf.name" class="inp" required data-test="px-s-name"><FieldError of="name" /></div>
                <div class="fld"><label>{{ t('px_s_name_ar') }}</label><input v-model="sf.name_ar" class="inp" dir="rtl" data-test="px-s-name-ar"><FieldError of="name_ar" /></div>
                <div class="fld"><label>{{ t('px_s_phone') }}</label><input v-model="sf.phone" class="inp" dir="ltr" data-test="px-s-phone"><FieldError of="phone" /></div>
                <div class="fld"><label>{{ t('px_s_tax') }}</label><input v-model="sf.tax_number" class="inp" dir="ltr" data-test="px-s-tax"><FieldError of="tax_number" /></div>
            </div></div>
            <div class="mf"><button class="btn line" type="button" @click="editing = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="sf.processing || !sf.name.trim()" data-test="px-s-save">{{ t('save') }}</button></div>
        </form>
    </Modal>
</template>
