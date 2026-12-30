<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// One page for adding a service and for editing one.
const props = defineProps({ service: { type: Object, default: null }, categories: Array, currency: String, vat_on: Boolean, vat_rate: Number });
const { t } = useT();
const editing = !!props.service;
const s = props.service ?? {};

const form = useForm({
    name: s.name ?? '', name_ar: s.name_ar ?? '', category: s.category ?? props.categories[0], price: s.price ?? '', cost: s.cost ?? '',
    duration_minutes: s.duration_minutes ?? 20, taxable: s.taxable ?? false, is_active: s.is_active ?? true,
});

const margin = computed(() => {
    const p = Number(form.price), c = form.cost === '' || form.cost === null ? null : Number(form.cost);
    return c === null || !(p > 0) ? null : Math.round(((p - c) / p) * 1000) / 10;
});
const submit = () => (editing ? form.patch(`/services/${props.service.id}`, { preserveScroll: true }) : form.post('/services', { preserveScroll: true }));
</script>

<template>
    <Head :title="editing ? t('sv_edit') : t('sv_new')" />
    <PageHeader :title="editing ? t('sv_edit') : t('sv_new')" :subtitle="t('sv_form_sub')">
        <Link href="/services" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="grid g-21" @submit.prevent="submit" novalidate>
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('sv_card_service')" acc="blue">
                <div class="form">
                    <div class="fld"><label>{{ t('sv_l_name_en') }}</label><input v-model="form.name" class="inp" required><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('sv_l_name_ar') }}</label><input v-model="form.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                    <div class="fld"><label>{{ t('sv_l_category') }}</label>
                        <select v-model="form.category" class="inp"><option v-for="c in categories" :key="c" :value="c">{{ t('sv_cat_' + c) }}</option></select><FieldError of="category" /></div>
                    <div class="fld"><label>{{ t('sv_l_duration') }}</label><input v-model="form.duration_minutes" class="inp" type="number" min="5" max="480" step="5" dir="ltr">
                        <div class="hint">{{ t('sv_hint_duration') }}</div><div v-if="form.errors.duration_minutes" class="err">{{ form.errors.duration_minutes }}</div></div>
                    <div class="fld"><label>{{ t('sv_l_price') }} ({{ currency }})</label><input v-model="form.price" class="inp" type="number" min="0" step="0.01" dir="ltr" required><div v-if="form.errors.price" class="err">{{ form.errors.price }}</div></div>
                    <div class="fld"><label>{{ t('sv_l_cost') }} ({{ currency }})</label><input v-model="form.cost" class="inp" type="number" min="0" step="0.01" dir="ltr"><div class="hint">{{ t('sv_hint_cost') }}</div><FieldError of="cost" /></div>
                </div>
            </Card>

            <Card acc="teal">
                <div v-if="vat_on" class="setup-row">
                    <div style="flex:1"><div class="t">{{ t('sv_l_taxable') }} <span class="mute" dir="ltr">({{ vat_rate }}%)</span></div></div>
                    <button type="button" class="sw" :class="{ on: form.taxable }" role="switch" :aria-checked="form.taxable" :aria-label="t('sv_l_taxable')" @click="form.taxable = !form.taxable"></button>
                </div>
                <div class="setup-row">
                    <div style="flex:1"><div class="t">{{ t('sv_l_active') }}</div></div>
                    <button type="button" class="sw" :class="{ on: form.is_active }" role="switch" :aria-checked="form.is_active" :aria-label="t('sv_l_active')" @click="form.is_active = !form.is_active"></button>
                </div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('sv_card_summary')" acc="green">
                <dl class="kv">
                    <dt>{{ t('sv_l_price') }}</dt><dd dir="ltr">{{ form.price === '' ? '—' : form.price }} {{ currency }}</dd>
                    <dt>{{ t('sv_margin') }}</dt><dd dir="ltr"><span v-if="margin === null">—</span><span v-else :class="{ pos: margin > 50 }">{{ margin }}%</span></dd>
                    <dt>{{ t('sv_col_duration') }}</dt><dd dir="ltr">{{ t('sv_min', { n: form.duration_minutes || 0 }) }}</dd>
                </dl>
                <button class="btn" type="submit" style="width:100%;margin-top:16px" :disabled="form.processing"><Icon name="check" size="sm" />{{ editing ? t('save_changes') : t('save') }}</button>
            </Card>
        </div>
    </form>
</template>
