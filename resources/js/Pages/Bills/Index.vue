<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';
import { money } from '@/lib/format';

const props = defineProps({ bills: Object, filters: Object, suppliers: Array, currency: String, owed: Number, late: Number, can_pay: Boolean });
const { t, nm } = useT();

const [tab, openTab] = useTab(['bills', 'suppliers'], 'bills');
const f = reactive({ q: props.filters.q, status: props.filters.status, supplier: props.filters.supplier });
let timer;
const refresh = () => router.get('/bills', { q: f.q || undefined, status: f.status || undefined, supplier: f.supplier || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (s) => { f.status = s; refresh(); };
const badge = (s) => ({ unpaid: 'warn', part: 'info', paid: 'ok', cancelled: 'mute' }[s] ?? 'mute');

const open = ref(false);
const sf = useForm({ name: '', name_ar: '', phone: '', tax_number: '' });
const saveSupplier = () => sf.post('/suppliers', { preserveScroll: true, onSuccess: () => { open.value = false; sf.reset(); } });
</script>

<template>
    <Head :title="t('px_bills_title')" />
    <PageHeader :title="t('px_bills_title')" :subtitle="t('px_bills_sub')">
        <ExportButtons :list="tab === 'bills' ? 'bills' : null" />
        <button type="button" class="btn line" data-test="px-supplier-open" @click="open = true"><Icon name="plus" size="sm" />{{ t('px_supplier_new') }}</button>
        <Link href="/bills/new" class="btn" data-test="px-bill-new"><Icon name="plus" size="sm" />{{ t('px_bill_new') }}</Link>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('px_owed')" :value="`${money(owed)} ${currency}`" icon="truck" color="amber" />
        <Tile :label="t('px_late')" :value="`${money(late)} ${currency}`" icon="clock" color="red" />
    </div>

    <div class="chips" style="margin-bottom:12px"><button v-for="k in ['bills', 'suppliers']" :key="k" type="button" class="chip" :class="{ on: tab === k }" :data-test="'px-tab-' + k" @click="openTab(k)">{{ k === 'bills' ? t('px_col_bill') : t('px_suppliers') }}</button></div>

    <template v-if="tab === 'bills'">
        <div class="toolbar">
            <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('px_search')" :aria-label="t('px_search')" @input="typing"></div>
            <div class="chips"><button v-for="s in ['', 'unpaid', 'part', 'paid', 'cancelled']" :key="s" type="button" class="chip" :class="{ on: f.status === s }" @click="pick(s)">{{ s ? t('px_st_' + s) : t('px_all') }}</button></div>
        </div>
        <div class="tw"><table class="tbl">
            <thead><tr><th>{{ t('px_col_bill') }}</th><th>{{ t('px_col_supplier') }}</th><th>{{ t('px_col_due') }}</th><th class="num">{{ t('px_col_payable') }}</th><th class="num">{{ t('px_col_paid') }}</th><th class="num">{{ t('px_col_balance') }}</th><th>{{ t('px_col_status') }}</th></tr></thead>
            <tbody>
                <tr v-for="b in bills.data" :key="b.id" class="rowlink" data-test="px-bill" @click="router.visit(`/bills/${b.id}`)">
                    <td><Link :href="`/bills/${b.id}`" class="b" dir="ltr" @click.stop>{{ b.number }}</Link><div class="xs mute" dir="ltr">{{ b.date }}<template v-if="b.ref"> · {{ b.ref }}</template></div></td>
                    <td>{{ nm(b.supplier) }}</td>
                    <td dir="ltr"><span :class="{ neg: b.late }">{{ b.due ?? '—' }}</span></td>
                    <td class="num" dir="ltr">{{ money(b.payable) }}</td><td class="num" dir="ltr">{{ money(b.paid) }}</td><td class="num" dir="ltr"><b :class="{ neg: b.late }">{{ money(b.balance) }}</b></td>
                    <td><span class="bd" :class="badge(b.status)">{{ t('px_st_' + b.status) }}</span></td>
                </tr>
                <tr v-if="!bills.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('px_no_bills') }}</td></tr>
            </tbody>
        </table><Pager :data="bills" /></div>
    </template>

    <div v-else class="tw"><table class="tbl">
        <thead><tr><th>{{ t('px_col_supplier') }}</th><th>{{ t('px_s_phone') }}</th><th class="num">{{ t('px_owed') }}</th></tr></thead>
        <tbody>
            <tr v-for="s in suppliers" :key="s.id" class="rowlink" data-test="px-supplier" @click="router.visit(`/suppliers/${s.id}`)">
                <td><Link :href="`/suppliers/${s.id}`" class="b" @click.stop>{{ nm(s) }}</Link></td><td dir="ltr">{{ s.phone }}</td><td class="num" dir="ltr"><b>{{ money(s.owed) }}</b></td>
            </tr>
            <tr v-if="!suppliers.length"><td colspan="3" class="mute" style="text-align:center;padding:32px">{{ t('px_none') }}</td></tr>
        </tbody>
    </table></div>

    <Modal v-if="open" class="no-print" @close="open = false">
        <form class="mdl" novalidate @submit.prevent="saveSupplier">
            <div class="mh"><h3>{{ t('px_supplier_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('px_s_name') }}</label><input v-model="sf.name" class="inp" data-test="px-s-name"><div v-if="sf.errors.name" class="err">{{ sf.errors.name }}</div></div>
                <div class="fld"><label>{{ t('px_s_name_ar') }}</label><input v-model="sf.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                <div class="fld"><label>{{ t('px_s_phone') }}</label><input v-model="sf.phone" class="inp" dir="ltr"><FieldError of="phone" /></div>
                <div class="fld"><label>{{ t('px_s_tax') }}</label><input v-model="sf.tax_number" class="inp" dir="ltr"><FieldError of="tax_number" /></div>
            </div></div>
            <div class="mf"><button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!sf.name.trim()" data-test="px-s-save">{{ t('save') }}</button></div>
        </form>
    </Modal>
</template>
