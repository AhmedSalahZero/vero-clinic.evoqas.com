<script setup>
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';

const props = defineProps({ company: Object, settings: Object, features: Object, branch_list: Array, branch_limit: Object, currency_locked: Boolean });
const { t, nm } = useT();

const [tab, openTab] = useTab(['org', 'branches', 'accounting'], 'org');

const org = useForm({
    name: props.company.name, name_ar: props.company.name_ar ?? '', commercial_register: props.company.commercial_register ?? '',
    tax_number: props.company.tax_number ?? '', phone: props.company.phone ?? '', email: props.company.email ?? '',
});
const acc = useForm({ ...props.settings, extra_currencies: [...(props.settings.extra_currencies ?? [])], currency: props.company.currency });
// the additional currencies are typed as "USD, EUR"
const currenciesText = ref((props.settings.extra_currencies ?? []).join(', '));
const parseCurrencies = () => { acc.extra_currencies = [...new Set(currenciesText.value.split(/[\s,;،]+/).map((c) => c.trim().toUpperCase()).filter((c) => /^[A-Z]{3}$/.test(c)))]; };

const saveOrg = () => org.patch('/settings/organization', { preserveScroll: true });
const saveAcc = () => acc.patch('/settings/accounting', { preserveScroll: true });

// branches
const open = ref(false);
const editing = ref(null);
const bf = useForm({ name: '', name_ar: '', code: '', address: '', phone: '' });
const startBranch = (b = null) => {
    editing.value = b; bf.clearErrors();
    Object.assign(bf, b ? { name: b.name, name_ar: b.name_ar ?? '', code: b.code ?? '', address: b.address ?? '', phone: b.phone ?? '' } : { name: '', name_ar: '', code: '', address: '', phone: '' });
    open.value = true;
};
const saveBranch = () => {
    const done = { preserveScroll: true, onSuccess: () => (open.value = false) };
    editing.value ? bf.patch(`/settings/branches/${editing.value.id}`, done) : bf.post('/settings/branches', done);
};
const toggleBranch = (b) => router.patch(`/settings/branches/${b.id}/toggle-active`, { on: !b.is_active }, { preserveScroll: true });

const months = Array.from({ length: 12 }, (_, i) => i + 1);
</script>

<template>
    <Head :title="t('settings')" />
    <PageHeader :title="t('settings')" :subtitle="t('settings_sub')">
        <a href="/data-export" class="btn line" data-act="data-export"><Icon name="download" size="sm" />{{ t('dx_open') }}</a>
    </PageHeader>

    <div class="tabs" role="tablist">
        <button v-for="k in ['org', 'branches', 'accounting']" :key="k" type="button" role="tab" :class="{ on: tab === k }" :aria-selected="tab === k" @click="openTab(k)">{{ t('tab_' + k) }}</button>
    </div>

    <!-- Organization -->
    <Card v-if="tab === 'org'" :title="t('tab_org')">
        <form class="form" @submit.prevent="saveOrg" novalidate>
            <div class="fld"><label>{{ t('name_en') }}</label><input v-model="org.name" class="inp" required><div v-if="org.errors.name" class="err">{{ org.errors.name }}</div></div>
            <div class="fld"><label>{{ t('name_ar') }}</label><input v-model="org.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
            <div class="fld"><label>{{ t('commercial_register') }}</label><input v-model="org.commercial_register" class="inp" dir="ltr"><FieldError of="commercial_register" /></div>
            <div class="fld"><label>{{ t('tax_number') }}</label><input v-model="org.tax_number" class="inp" dir="ltr"><FieldError of="tax_number" /></div>
            <div class="fld"><label>{{ t('phone') }}</label><input v-model="org.phone" class="inp" dir="ltr"><FieldError of="phone" /></div>
            <div class="fld"><label>{{ t('email') }}</label><input v-model="org.email" class="inp" type="email" dir="ltr"><div v-if="org.errors.email" class="err">{{ org.errors.email }}</div></div>
            <div class="fld" style="grid-column:1/-1;align-items:flex-start"><button class="btn" type="submit" :disabled="org.processing">{{ t('save') }}</button></div>
        </form>
    </Card>

    <!-- Branches -->
    <Card v-if="tab === 'branches'" :title="t('tab_branches')" :sub="branch_limit.max !== null ? t('branches_used', { used: branch_limit.used, max: branch_limit.max }) : null" pad0>
        <template #acts>
            <button class="btn sm" type="button" :disabled="!features.branches" @click="startBranch()"><Icon name="plus" size="sm" />{{ t('add_branch') }}</button>
        </template>
        <div v-if="!features.branches" class="note info" style="margin:16px"><Icon name="info" size="sm" /><span>{{ t('branches_off_note') }}</span></div>
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('branch_col') }}</th><th>{{ t('code') }}</th><th>{{ t('phone') }}</th><th>{{ t('status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="b in branch_list" :key="b.id">
                        <td><b>{{ nm(b) }}</b><div class="xs mute">{{ b.address }}</div></td>
                        <td dir="ltr">{{ b.code }}</td>
                        <td dir="ltr">{{ b.phone }}</td>
                        <td><span class="bd" :class="b.is_active ? 'ok' : 'bad'">{{ b.is_active ? t('active') : t('inactive') }}</span></td>
                        <td class="num" style="white-space:nowrap">
                            <button class="btn line sm" type="button" @click="startBranch(b)">{{ t('edit') }}</button>
                            <button class="btn line sm" type="button" @click="toggleBranch(b)">{{ b.is_active ? t('deactivate') : t('reactivate') }}</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Card>

    <!-- Tax & accounting -->
    <Card v-if="tab === 'accounting'" :title="t('tab_accounting')">
        <form class="form" @submit.prevent="saveAcc" novalidate>
            <div class="fld"><label>{{ t('currency') }}</label>
                <input v-model="acc.currency" class="inp" dir="ltr" maxlength="8" :disabled="currency_locked">
                <div v-if="currency_locked" class="xs mute">{{ t('currency_locked') }}</div><FieldError of="currency" /></div>
            <div class="fld"><label>{{ t('rounding') }}</label>
                <select v-model="acc.rounding" class="inp"><option value="two">{{ t('round_two') }}</option><option value="whole">{{ t('round_whole') }}</option></select><FieldError of="rounding" /></div>
            <div class="fld"><label>{{ t('vat_rate') }} (%)</label><input v-model="acc.vat_rate" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr">
                <div v-if="!features.vat" class="xs mute">{{ t('vat_off_hint') }}</div><div v-if="acc.errors.vat_rate" class="err">{{ acc.errors.vat_rate }}</div></div>
            <div class="fld"><label>{{ t('wht_sales') }} (%)</label><input v-model="acc.wht_sales" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><FieldError of="wht_sales" /></div>
            <div class="fld"><label>{{ t('wht_purchases') }} (%)</label><input v-model="acc.wht_purchases" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr">
                <div v-if="!features.wht" class="xs mute">{{ t('wht_off_hint') }}</div><FieldError of="wht_purchases" /></div>
            <div class="fld"><label>{{ t('fiscal_year_start') }}</label>
                <select v-model="acc.fiscal_year_start" class="inp"><option v-for="m in months" :key="m" :value="m">{{ t('month_' + m) }}</option></select><FieldError of="fiscal_year_start" /></div>
            <div class="fld"><label>{{ t('posting_mode') }}</label>
                <select v-model="acc.posting_mode" class="inp"><option value="auto">{{ t('post_auto') }}</option><option value="manual">{{ t('post_manual') }}</option></select><FieldError of="posting_mode" /></div>
            <div class="fld"><label>{{ t('st_discount_staff') }} (%)</label><input v-model="acc.discount_limit_staff" class="inp" type="number" min="0" max="100" step="0.5" dir="ltr"><div class="hint">{{ t('st_discount_hint') }}</div><FieldError of="discount_limit_staff" /></div>
            <div class="fld"><label>{{ t('st_discount_manager') }} (%)</label><input v-model="acc.discount_limit_manager" class="inp" type="number" min="0" max="100" step="0.5" dir="ltr"><FieldError of="discount_limit_manager" /></div>
            <div class="fld"><label>{{ t('st_refund_limit') }}</label><input v-model="acc.refund_limit_staff" class="inp" type="number" min="0" step="1" dir="ltr"><div class="hint">{{ t('st_refund_hint') }}</div><FieldError of="refund_limit_staff" /></div>
            <div class="fld full"><label>{{ t('st_packages_pay') }}</label><div class="row" style="gap:10px"><button type="button" class="sw" :class="{ on: acc.packages_need_payment }" role="switch" :aria-checked="!!acc.packages_need_payment" :aria-label="t('st_packages_pay')" @click="acc.packages_need_payment = !acc.packages_need_payment"></button><span class="hint">{{ t('st_packages_pay_hint') }}</span></div></div>
            <div class="fld full"><label>{{ t('st_extra_currencies') }}</label><input v-model="currenciesText" class="inp" dir="ltr" placeholder="USD, EUR" @input="parseCurrencies"><div class="hint">{{ t('st_extra_currencies_hint', { main: company.currency }) }}</div><FieldError of="extra_currencies" /></div>
            <div class="fld"><label>{{ t('period_lock') }}</label>
                <select v-model="acc.period_lock" class="inp"><option value="monthly">{{ t('lock_monthly') }}</option><option value="quarterly">{{ t('lock_quarterly') }}</option></select><FieldError of="period_lock" /></div>
            <div class="fld" style="grid-column:1/-1;align-items:flex-start"><button class="btn" type="submit" :disabled="acc.processing">{{ t('save') }}</button></div>
        </form>
    </Card>

    <Modal v-if="open" @close="open = false">
        <form class="mdl" @submit.prevent="saveBranch" novalidate>
            <div class="mh"><h3>{{ editing ? t('edit_branch') : t('add_branch') }}</h3><span class="sp"></span>
                <button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('name_en') }}</label><input v-model="bf.name" class="inp" required><div v-if="bf.errors.name" class="err">{{ bf.errors.name }}</div></div>
                <div class="fld"><label>{{ t('name_ar') }}</label><input v-model="bf.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                <div class="fld"><label>{{ t('code') }}</label><input v-model="bf.code" class="inp" dir="ltr" maxlength="20"><FieldError of="code" /></div>
                <div class="fld"><label>{{ t('phone') }}</label><input v-model="bf.phone" class="inp" dir="ltr"><FieldError of="phone" /></div>
                <div class="fld" style="grid-column:1/-1"><label>{{ t('address') }}</label><input v-model="bf.address" class="inp"><FieldError of="address" /></div>
            </div></div>
            <div class="mf">
                <button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="bf.processing">{{ t('save') }}</button>
            </div>
        </form>
    </Modal>
</template>
