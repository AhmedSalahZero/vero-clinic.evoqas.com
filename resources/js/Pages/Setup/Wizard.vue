<script setup>
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ company: Object, settings: Object, features: Object, catalog: Array, currency_locked: Boolean, for_platform: Boolean, start_step: { type: Number, default: 1 } });
const { t, tt, nm } = useT();

const step = ref(props.start_step);
const qs = props.for_platform ? { company: props.company.id } : {};
const url = (n) => `/setup/step/${n}`;

const s1 = useForm({ ...qs, name: props.company.name, name_ar: props.company.name_ar ?? '', clinic_type: props.company.clinic_type, country: props.company.country, currency: props.company.currency, default_language: props.settings.default_language });
const s2 = useForm({ ...qs, features: { ...props.features } });
const s3 = useForm({
    ...qs, vat_rate: props.settings.vat_rate, wht_sales: props.settings.wht_sales, wht_purchases: props.settings.wht_purchases,
    rounding: props.settings.rounding, fiscal_year_start: props.settings.fiscal_year_start, posting_mode: props.settings.posting_mode, period_lock: props.settings.period_lock,
});

const next = (form, n) => form.post(url(n), { preserveScroll: true, onSuccess: () => (step.value = n + 1) });
const finish = () => s3.post(url(3), { preserveScroll: true });

const flip = (key) => {
    const f = s2.features;
    f[key] = !f[key];
    if (key === 'dispense' && f.dispense) f.inventory = true;
    if (key === 'inventory' && !f.inventory) f.dispense = false;
};
const months = Array.from({ length: 12 }, (_, i) => i + 1);
const steps = ['setup_step_1', 'setup_step_2', 'setup_step_3'];
</script>

<template>
    <Head :title="t('setup_title')" />
    <PageHeader :title="t('setup_title')" :subtitle="`${nm(company)} — ${t('setup_sub')}`">
        <Link v-if="for_platform" href="/platform/organizations" class="btn line">{{ t('back_to_organizations') }}</Link>
    </PageHeader>

    <div v-if="company.completed" class="note ok"><Icon name="check" size="sm" /><span>{{ t('setup_already_done') }}</span></div>

    <div class="stepper" role="list">
        <div v-for="(k, i) in steps" :key="k" role="listitem" :data-n="i + 1" :class="{ on: step === i + 1, done: step > i + 1 }" :aria-current="step === i + 1 ? 'step' : null">{{ t(k) }}</div>
    </div>

    <!-- Step 1: who you are -->
    <Card v-if="step === 1" :title="t('setup_step_1')" :sub="t('setup_step_1_sub')">
        <form class="form" @submit.prevent="next(s1, 1)" novalidate>
            <div class="fld"><label>{{ t('name_en') }}</label><input v-model="s1.name" class="inp" required><div v-if="s1.errors.name" class="err">{{ s1.errors.name }}</div></div>
            <div class="fld"><label>{{ t('name_ar') }}</label><input v-model="s1.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
            <div class="fld"><label>{{ t('clinic_type') }}</label>
                <select v-model="s1.clinic_type" class="inp"><option v-for="k in ['general','dental','pediatrics','dermatology','physio','other']" :key="k" :value="k">{{ t('type_' + k) }}</option></select><FieldError of="clinic_type" /></div>
            <div class="fld"><label>{{ t('country') }}</label>
                <select v-model="s1.country" class="inp"><option v-for="c in ['EG','SA','AE','KW','QA','BH','OM','JO','LB','OTHER']" :key="c" :value="c === 'OTHER' ? 'XX' : c">{{ t('country_' + c.toLowerCase()) }}</option></select><FieldError of="country" /></div>
            <div class="fld"><label>{{ t('currency') }}</label><input v-model="s1.currency" class="inp" dir="ltr" maxlength="8" :disabled="currency_locked">
                <div v-if="currency_locked" class="xs mute">{{ t('currency_locked') }}</div><FieldError of="currency" /></div>
            <div class="fld"><label>{{ t('default_language') }}</label>
                <select v-model="s1.default_language" class="inp"><option value="en">English</option><option value="ar">العربية</option></select><FieldError of="default_language" /></div>
            <div class="fld" style="grid-column:1/-1;align-items:flex-start"><button class="btn" type="submit" :disabled="s1.processing">{{ t('save_and_continue') }}</button></div>
        </form>
    </Card>

    <!-- Step 2: modules — the Super Admin switches them; an organization admin only sees what the organization has -->
    <Card v-if="step === 2 && for_platform" :title="t('setup_step_2')" :sub="t('setup_step_2_sub')">
        <div class="grid g2" style="gap:0 24px">
            <div v-for="f in catalog" :key="f.key" class="setup-row">
                <span class="ico"><Icon :name="f.icon" size="sm" /></span>
                <div style="flex:1"><div class="t">{{ tt(f.en, f.ar) }}</div><div class="s">{{ tt(f.desc_en, f.desc_ar) }}</div>
                    <div v-if="f.key === 'dispense'" class="dep">{{ t('needs_inventory') }}</div></div>
                <button type="button" class="sw" :class="{ on: s2.features[f.key] }" role="switch" :aria-checked="s2.features[f.key]" :aria-label="tt(f.en, f.ar)" @click="flip(f.key)"></button>
            </div>
        </div>
        <div class="row" style="margin-top:18px;gap:10px">
            <button class="btn line" type="button" @click="step = 1">{{ t('back') }}</button>
            <button class="btn" type="button" :disabled="s2.processing" @click="next(s2, 2)">{{ t('save_and_continue') }}</button>
        </div>
    </Card>

    <Card v-if="step === 2 && !for_platform" :title="t('setup_step_2')" :sub="t('modules_set_by_platform')">
        <div class="grid g2" style="gap:0 24px">
            <div v-for="f in catalog" :key="f.key" class="setup-row" :class="{ 'is-off': !features[f.key] }">
                <span class="ico"><Icon :name="f.icon" size="sm" /></span>
                <div style="flex:1"><div class="t">{{ tt(f.en, f.ar) }}</div><div class="s">{{ tt(f.desc_en, f.desc_ar) }}</div></div>
                <span class="bd nodot" :class="features[f.key] ? 'ok' : 'mute'">{{ features[f.key] ? t('module_included') : t('module_not_included') }}</span>
            </div>
        </div>
        <div class="row" style="margin-top:18px;gap:10px">
            <button class="btn line" type="button" @click="step = 1">{{ t('back') }}</button>
            <button class="btn" type="button" @click="step = 3">{{ t('continue_btn') }}</button>
        </div>
    </Card>

    <!-- Step 3: books -->
    <Card v-if="step === 3" :title="t('setup_step_3')" :sub="t('setup_step_3_sub')">
        <form class="form" @submit.prevent="finish" novalidate>
            <div class="fld"><label>{{ t('fiscal_year_start') }}</label>
                <select v-model="s3.fiscal_year_start" class="inp"><option v-for="m in months" :key="m" :value="m">{{ t('month_' + m) }}</option></select><FieldError of="fiscal_year_start" /></div>
            <div class="fld"><label>{{ t('rounding') }}</label>
                <select v-model="s3.rounding" class="inp"><option value="two">{{ t('round_two') }}</option><option value="whole">{{ t('round_whole') }}</option></select><FieldError of="rounding" /></div>
            <div class="fld"><label>{{ t('vat_rate') }} (%)</label><input v-model="s3.vat_rate" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><div v-if="s3.errors.vat_rate" class="err">{{ s3.errors.vat_rate }}</div></div>
            <div class="fld"><label>{{ t('wht_sales') }} (%)</label><input v-model="s3.wht_sales" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><FieldError of="wht_sales" /></div>
            <div class="fld"><label>{{ t('wht_purchases') }} (%)</label><input v-model="s3.wht_purchases" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><FieldError of="wht_purchases" /></div>
            <div class="fld"><label>{{ t('posting_mode') }}</label>
                <select v-model="s3.posting_mode" class="inp"><option value="auto">{{ t('post_auto') }}</option><option value="manual">{{ t('post_manual') }}</option></select><FieldError of="posting_mode" /></div>
            <div class="fld"><label>{{ t('period_lock') }}</label>
                <select v-model="s3.period_lock" class="inp"><option value="monthly">{{ t('lock_monthly') }}</option><option value="quarterly">{{ t('lock_quarterly') }}</option></select><FieldError of="period_lock" /></div>
            <div class="fld" style="grid-column:1/-1;flex-direction:row;gap:10px">
                <button class="btn line" type="button" @click="step = 2">{{ t('back') }}</button>
                <button class="btn green" type="submit" :disabled="s3.processing"><Icon name="check" size="sm" />{{ t('finish_setup') }}</button>
            </div>
        </form>
    </Card>
</template>
