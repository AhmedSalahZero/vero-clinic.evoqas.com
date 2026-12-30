<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ insurer: { type: Object, default: null }, currency: String });
const { t } = useT();
const editing = !!props.insurer;
const i = props.insurer ?? {};

const form = useForm({
    name: i.name ?? '', name_ar: i.name_ar ?? '', type: i.type ?? 'insurance', credit_terms_days: i.credit_terms_days ?? 30, credit_limit: i.credit_limit ?? '',
    tax_number: i.tax_number ?? '', contact_name: i.contact_name ?? '', phone: i.phone ?? '', email: i.email ?? '', notes: i.notes ?? '', is_active: i.is_active ?? true,
});
const submit = () => (editing ? form.patch(`/insurers/${props.insurer.id}`, { preserveScroll: true }) : form.post('/insurers', { preserveScroll: true }));
</script>

<template>
    <Head :title="editing ? t('ins_edit') : t('ins_new')" />
    <PageHeader :title="editing ? t('ins_edit') : t('ins_new')" :subtitle="t('ins_form_sub')">
        <Link :href="editing ? `/insurers/${insurer.id}` : '/insurers'" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="grid g-21" @submit.prevent="submit" novalidate>
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('ins_details')" acc="blue">
                <div class="seg" style="margin-bottom:14px">
                    <button v-for="k in ['insurance', 'corporate']" :key="k" type="button" :class="{ on: form.type === k }" @click="form.type = k">{{ t('ins_type_' + k) }}</button>
                </div>
                <div class="form">
                    <div class="fld"><label>{{ t('ins_l_name') }}</label><input v-model="form.name" class="inp" required><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('ins_l_name_ar') }}</label><input v-model="form.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                    <div class="fld"><label>{{ t('ins_l_terms') }}</label><input v-model="form.credit_terms_days" class="inp" type="number" min="0" max="365" dir="ltr"><div v-if="form.errors.credit_terms_days" class="err">{{ form.errors.credit_terms_days }}</div></div>
                    <div class="fld"><label>{{ t('ins_l_limit') }} ({{ currency }})</label><input v-model="form.credit_limit" class="inp" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('ins_hint_limit') }}</div><FieldError of="credit_limit" /></div>
                    <div class="fld"><label>{{ t('ins_l_tax') }}</label><input v-model="form.tax_number" class="inp" dir="ltr"><FieldError of="tax_number" /></div>
                    <div class="fld"><label>{{ t('ins_l_contact') }}</label><input v-model="form.contact_name" class="inp"><FieldError of="contact_name" /></div>
                    <div class="fld"><label>{{ t('ins_l_phone') }}</label><input v-model="form.phone" class="inp" dir="ltr"><FieldError of="phone" /></div>
                    <div class="fld"><label>{{ t('ins_l_email') }}</label><input v-model="form.email" class="inp" type="email" dir="ltr"><div v-if="form.errors.email" class="err">{{ form.errors.email }}</div></div>
                    <div class="fld full"><label>{{ t('ins_l_notes') }}</label><textarea v-model="form.notes" class="inp"></textarea><FieldError of="notes" /></div>
                </div>
            </Card>
            <Card v-if="editing" acc="teal">
                <div class="setup-row"><div style="flex:1"><div class="t">{{ t('ins_l_active') }}</div></div>
                    <button type="button" class="sw" :class="{ on: form.is_active }" role="switch" :aria-checked="form.is_active" :aria-label="t('ins_l_active')" @click="form.is_active = !form.is_active"></button></div>
            </Card>
        </div>
        <div class="col sticky" style="gap:16px">
            <Card acc="green">
                <button class="btn" type="submit" style="width:100%" :disabled="form.processing"><Icon name="check" size="sm" />{{ editing ? t('save_changes') : t('save') }}</button>
            </Card>
        </div>
    </form>
</template>
