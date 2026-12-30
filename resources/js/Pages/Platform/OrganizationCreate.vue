<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { addMonths, money, parseDate, toDateString } from '@/lib/format';

// One page for "new organization" and "edit organization" (the edit page passes `company`, `admin` and the rest).
const props = defineProps({
    features: Array, presets: Object, default_end: String, needs_password: Boolean,
    company: { type: Object, default: null }, admin: { type: Object, default: null },
    active_users: { type: Number, default: 0 }, currency_locked: { type: Boolean, default: false },
});
const { t, tt, nm } = useT();
const editing = !!props.company;

const c = props.company;
const form = useForm({
    name: c?.name ?? '', name_ar: c?.name_ar ?? '', currency: c?.currency ?? 'EGP', clinic_type: c?.clinic_type ?? 'general',
    branch_name: 'Main branch', branch_name_ar: 'الفرع الرئيسي',
    features: c ? { ...c.features } : Object.fromEntries(props.features.map((f) => [f.key, true])),
    max_users: c?.max_users ?? 5, price_per_user: c ? c.price_per_user : '', subscription_ends_at: c?.subscription_ends_at ?? props.default_end,
    owner_name: props.admin?.name ?? '', owner_email: props.admin?.email ?? '', owner_password: '', owner_password_confirmation: '',
});

const preset = (key) => {
    const p = props.presets[key];
    form.name = p.name; form.name_ar = p.name_ar;
    for (const f of props.features) form.features[f.key] = !!p.features[f.key];
};
const flip = (key) => {
    form.features[key] = !form.features[key];
    if (key === 'dispense' && form.features.dispense) form.features.inventory = true;
    if (key === 'inventory' && !form.features.inventory) form.features.dispense = false;
};
const allOn = (on) => { for (const f of props.features) form.features[f.key] = on; };

// The end date is a plain date; the shortcuts count from today.
const plusMonths = (n) => {
    // New organization: counted from today. Editing: counted from the saved end date when it is still ahead (an extension).
    let d = new Date();
    if (editing && props.company.subscription_ends_at) {
        const saved = parseDate(props.company.subscription_ends_at);
        if (saved > d) d = saved;
    }
    form.subscription_ends_at = toDateString(addMonths(d, n));
};

const total = computed(() => (Number(form.max_users) || 0) * (Number(form.price_per_user) || 0));
const modulesOn = computed(() => Object.values(form.features).filter(Boolean).length);

const submit = () => (editing ? form.patch(`/platform/organizations/${props.company.id}`, { preserveScroll: true }) : form.post('/platform/organizations', { preserveScroll: true }));
</script>

<template>
    <Head :title="editing ? t('edit_organization') : t('new_organization')" />
    <PageHeader :title="editing ? t('edit_organization') : t('new_organization')" :subtitle="editing ? t('edit_organization_sub') : t('new_organization_sub')">
        <Link v-if="editing" :href="`/setup?company=${company.id}`" class="btn line">{{ t('open_setup_wizard') }}</Link>
        <Link href="/platform/organizations" class="btn line">{{ t('back_to_organizations') }}</Link>
    </PageHeader>

    <form class="split" @submit.prevent="submit" novalidate>
        <div class="col" style="gap:18px;min-width:0">

            <!-- Who the customer is -->
            <Card :title="t('org_details')" :sub="t('org_details_sub')" acc="blue">
                <div v-if="!editing" class="chips mb">
                    <span class="small mute">{{ t('try_profile') }}</span>
                    <button v-for="(p, k) in presets" :key="k" class="chip" type="button" @click="preset(k)">{{ tt(p.name, p.name_ar) }}</button>
                </div>
                <div class="form">
                    <div class="fld"><label>{{ t('name_en') }}</label><input v-model="form.name" class="inp" required><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('name_ar') }}</label><input v-model="form.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                    <div class="fld"><label>{{ t('clinic_type') }}</label>
                        <select v-model="form.clinic_type" class="inp">
                            <option v-for="k in ['general','dental','pediatrics','dermatology','physio','other']" :key="k" :value="k">{{ t('type_' + k) }}</option>
                        </select><FieldError of="clinic_type" /></div>
                    <div class="fld"><label>{{ t('currency') }}</label><input v-model="form.currency" class="inp" dir="ltr" maxlength="8" :disabled="currency_locked">
                        <div v-if="currency_locked" class="hint">{{ t('currency_locked') }}</div><FieldError of="currency" /></div>
                </div>
            </Card>

            <!-- Which modules it gets -->
            <Card :title="t('modules_title')" :sub="t('modules_title_sub')" acc="teal">
                <template #acts>
                    <button class="btn ghost xs" type="button" @click="allOn(true)">{{ t('select_all') }}</button>
                    <button class="btn ghost xs" type="button" @click="allOn(false)">{{ t('clear_all') }}</button>
                </template>
                <div class="grid g2" style="gap:0 24px">
                    <div v-for="f in features" :key="f.key" class="setup-row">
                        <span class="ico"><Icon :name="f.icon" size="sm" /></span>
                        <div style="flex:1"><div class="t">{{ tt(f.en, f.ar) }}</div>
                            <div v-if="f.key === 'dispense'" class="dep">{{ t('needs_inventory') }}</div></div>
                        <button type="button" class="sw" :class="{ on: form.features[f.key] }" role="switch" :aria-checked="form.features[f.key]" :aria-label="tt(f.en, f.ar)" @click="flip(f.key)"></button>
                    </div>
                </div>
            </Card>

            <!-- What it buys, and until when -->
            <Card :title="t('subscription_terms')" :sub="t('subscription_terms_sub')" acc="green">
                <div class="form">
                    <div class="fld"><label>{{ t('users_bought') }}</label>
                        <input v-model="form.max_users" class="inp" type="number" :min="Math.max(1, active_users)" step="1" dir="ltr" required>
                        <div class="hint">{{ t('users_bought_hint') }}</div>
                        <div v-if="editing" class="hint">{{ t('users_active_now', { n: active_users }) }}</div>
                        <div v-if="form.errors.max_users" class="err">{{ form.errors.max_users }}</div></div>
                    <div class="fld"><label>{{ t('price_per_user_month') }} ({{ form.currency }})</label>
                        <input v-model="form.price_per_user" class="inp" type="number" min="0" step="0.01" dir="ltr" required>
                        <div v-if="form.errors.price_per_user" class="err">{{ form.errors.price_per_user }}</div></div>
                    <div class="fld"><label>{{ t('subscription_end_date') }}</label>
                        <input v-model="form.subscription_ends_at" class="inp" type="date" dir="ltr" required>
                        <div class="hint">{{ t('end_date_hint') }}</div>
                        <div v-if="form.errors.subscription_ends_at" class="err">{{ form.errors.subscription_ends_at }}</div>
                        <div class="chips" style="margin-top:4px">
                            <button v-for="n in [1, 3, 6, 12]" :key="n" class="chip" type="button" @click="plusMonths(n)">{{ t('plus_months', { n }) }}</button>
                        </div></div>
                </div>
            </Card>

            <!-- Who runs it -->
            <Card :title="t('org_admin')" :sub="t('org_admin_sub')" acc="violet">
                <div class="form">
                    <div class="fld"><label>{{ t('full_name') }}</label><input v-model="form.owner_name" class="inp" required><div v-if="form.errors.owner_name" class="err">{{ form.errors.owner_name }}</div></div>
                    <div class="fld"><label>{{ t('email') }}</label><input v-model="form.owner_email" class="inp" type="email" dir="ltr" required><div v-if="form.errors.owner_email" class="err">{{ form.errors.owner_email }}</div></div>
                    <template v-if="needs_password">
                        <div class="fld"><label>{{ editing && admin ? t('new_password_optional') : t('password') }}</label><input v-model="form.owner_password" class="inp" type="password" dir="ltr" autocomplete="new-password" required><div v-if="form.errors.owner_password" class="err">{{ form.errors.owner_password }}</div></div>
                         <div class="fld"><label>{{ t('confirm_password') }}</label><input v-model="form.owner_password_confirmation" class="inp" type="password" dir="ltr" autocomplete="new-password" :required="!editing || !admin"></div>
                    </template>
                </div>
                <div v-if="editing && !admin" class="note" style="margin:14px 0 0"><Icon name="alert" size="sm" /><span>{{ t('admin_missing_note') }}</span></div>
                <div v-if="!needs_password" class="note info" style="margin:14px 0 0"><Icon name="info" size="sm" /><span>{{ t('org_admin_invite_note') }}</span></div>
            </Card>
        </div>

        <!-- The bill, as it will be -->
        <aside class="sticky">
            <Card :title="t('summary')" acc="green">
                <div class="sumline">
                    <div class="sumname">{{ form.name || t('new_organization') }}</div>
                    <div class="xs mute">{{ t('type_' + form.clinic_type) }}</div>
                </div>
                <div class="sumtotal">
                    <div class="xs mute">{{ t('monthly_total') }}</div>
                    <div class="big" dir="ltr">{{ money(total) }}<small>{{ form.currency }}</small></div>
                    <div class="xs mute" dir="ltr">{{ t('users_times_price', { users: Number(form.max_users) || 0, price: money(form.price_per_user) }) }} {{ t('per_month') }}</div>
                </div>
                <dl class="kv">
                    <dt>{{ t('subscription_ends') }}</dt><dd dir="ltr">{{ form.subscription_ends_at || '—' }}</dd>
                    <dt>{{ t('modules_title') }}</dt><dd>{{ t('modules_selected', { n: modulesOn }) }}</dd>
                    <dt>{{ t('org_admin') }}</dt><dd>{{ form.owner_name || '—' }}</dd>
                </dl>
                <button class="btn" type="submit" style="width:100%;margin-top:18px" :disabled="form.processing"><Icon name="check" size="sm" />{{ editing ? t('save_changes') : t('create_organization_btn') }}</button>
                <Link href="/platform/organizations" class="btn line" style="width:100%;margin-top:8px">{{ t('cancel') }}</Link>
            </Card>
        </aside>
    </form>
</template>
