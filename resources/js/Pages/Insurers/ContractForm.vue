<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// One page for adding a contract and for editing one: its terms and its price list.
const props = defineProps({ insurer: Object, contract: { type: Object, default: null }, services: Array, categories: Array, currency: String, today: String });
const { t, nm } = useT();
const editing = !!props.contract;
const c = props.contract ?? {};

const form = useForm({
    name: c.name ?? '', starts_on: c.starts_on ?? props.today, ends_on: c.ends_on ?? '', copay_percent: c.copay_percent ?? 20,
    unlisted_covered: c.unlisted_covered ?? true, notes: c.notes ?? '', is_active: c.is_active ?? true, items: [],
});

// The price list: a row per service of the organization; the ticked ones are "on the list".
const rows = reactive(props.services.map((s) => ({ ...s, price: s.price ?? '' })));
const q = ref('');
const shown = computed(() => rows.filter((r) => !q.value.trim() || (r.name + ' ' + (r.name_ar ?? '') + ' ' + r.code).toLowerCase().includes(q.value.trim().toLowerCase())));
const listed = computed(() => rows.filter((r) => r.listed).length);

const pct = ref(0);
const apply = () => rows.filter((r) => r.listed).forEach((r) => { r.price = Math.round(r.standard * (1 + Number(pct.value || 0) / 100) * 100) / 100; });
const setAll = (on) => shown.value.forEach((r) => { r.listed = on; });

const submit = () => {
    form.items = rows.filter((r) => r.listed).map((r) => ({ service_id: r.id, price: r.price === '' ? null : r.price, covered: r.covered, needs_approval: r.covered && r.needs_approval }));
    editing ? form.patch(`/contracts/${props.contract.id}`, { preserveScroll: true }) : form.post(`/insurers/${props.insurer.id}/contracts`, { preserveScroll: true });
};
</script>

<template>
    <Head :title="editing ? t('ins_cf_title_edit') : t('ins_cf_title_new')" />
    <PageHeader :title="`${editing ? t('ins_cf_title_edit') : t('ins_cf_title_new')} — ${nm(insurer)}`" :subtitle="t('ins_cf_sub')">
        <Link :href="`/insurers/${insurer.id}`" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="grid g-21" @submit.prevent="submit" novalidate>
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('ins_cf_terms')" acc="blue">
                <div class="form">
                    <div class="fld full"><label>{{ t('ins_cf_name') }}</label><input v-model="form.name" class="inp" required><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('ins_cf_start') }}</label><input v-model="form.starts_on" class="inp" type="date" dir="ltr" required><div v-if="form.errors.starts_on" class="err">{{ form.errors.starts_on }}</div></div>
                    <div class="fld"><label>{{ t('ins_cf_end') }}</label><input v-model="form.ends_on" class="inp" type="date" dir="ltr"><div v-if="form.errors.ends_on" class="err">{{ form.errors.ends_on }}</div></div>
                    <div class="fld"><label>{{ t('ins_cf_copay') }}</label><input v-model="form.copay_percent" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr"><div v-if="form.errors.copay_percent" class="err">{{ form.errors.copay_percent }}</div></div>
                    <div class="fld full"><label>{{ t('ins_l_notes') }}</label><textarea v-model="form.notes" class="inp"></textarea><FieldError of="notes" /></div>
                </div>
                <div class="setup-row">
                    <div style="flex:1"><div class="t">{{ t('ins_cf_unlisted') }}</div><div class="small mute">{{ t('ins_cf_unlisted_hint') }}</div></div>
                    <button type="button" class="sw" :class="{ on: form.unlisted_covered }" role="switch" :aria-checked="form.unlisted_covered" :aria-label="t('ins_cf_unlisted')" @click="form.unlisted_covered = !form.unlisted_covered"></button>
                </div>
                <div class="setup-row">
                    <div style="flex:1"><div class="t">{{ t('ins_cf_active') }}</div></div>
                    <button type="button" class="sw" :class="{ on: form.is_active }" role="switch" :aria-checked="form.is_active" :aria-label="t('ins_cf_active')" @click="form.is_active = !form.is_active"></button>
                </div>
            </Card>

            <Card :title="t('ins_cf_prices')" :sub="t('ins_cf_prices_sub')" acc="teal" pad0>
                <div class="toolbar" style="padding:14px 16px 0">
                    <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="q" class="inp" :placeholder="t('ins_cf_search')" :aria-label="t('ins_cf_search')"></div>
                    <button type="button" class="btn ghost sm" @click="setAll(true)">{{ t('ins_cf_tick_all') }}</button>
                    <button type="button" class="btn ghost sm" @click="setAll(false)">{{ t('ins_cf_untick') }}</button>
                    <span class="sp"></span>
                    <label class="row small" style="gap:6px">{{ t('ins_cf_fill_pct') }}<input v-model="pct" class="inp sm" style="width:80px" type="number" step="0.5" dir="ltr"></label>
                    <button type="button" class="btn soft sm" @click="apply">{{ t('ins_cf_fill_btn') }}</button>
                </div>
                <div class="tw" style="border:0;box-shadow:none">
                    <table class="tbl dense">
                        <thead><tr><th>{{ t('ins_cf_col_in') }}</th><th>{{ t('ins_cf_col_service') }}</th><th class="num">{{ t('ins_cf_col_std') }}</th><th class="num">{{ t('ins_cf_col_price') }}</th><th>{{ t('ins_cf_col_covered') }}</th><th>{{ t('ins_cf_col_approval') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="r in shown" :key="r.id" :class="{ 'is-off': !r.listed }">
                                <td><span class="cb" :class="{ on: r.listed }" role="checkbox" :aria-checked="r.listed" tabindex="0" @click="r.listed = !r.listed" @keydown.space.prevent="r.listed = !r.listed"></span></td>
                                <td><b>{{ nm(r) }}</b> <span class="xs mute" dir="ltr">{{ r.code }}</span><div class="xs mute">{{ t('sv_cat_' + r.category) }}</div></td>
                                <td class="num" dir="ltr">{{ money(r.standard) }}</td>
                                <td class="num"><input v-model="r.price" class="inp sm" style="width:110px;text-align:end" type="number" min="0" step="0.01" dir="ltr" :disabled="!r.listed" :placeholder="money(r.standard)" :aria-label="nm(r)"></td>
                                <td><button type="button" class="sw" :class="{ on: r.covered }" role="switch" :aria-checked="r.covered" :aria-label="t('ins_cf_col_covered')" :disabled="!r.listed" @click="r.covered = !r.covered"></button></td>
                                <td><button type="button" class="sw" :class="{ on: r.needs_approval && r.covered }" role="switch" :aria-checked="r.needs_approval && r.covered" :aria-label="t('ins_cf_col_approval')" :disabled="!r.listed || !r.covered" @click="r.needs_approval = !r.needs_approval"></button></td>
                            </tr>
                            <tr v-if="!rows.length"><td colspan="6" class="mute" style="text-align:center;padding:24px">{{ t('sv_none') }}</td></tr>
                        </tbody>
                    </table>
                </div>
                <FieldError of="items" />
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('sv_card_summary')" acc="green">
                <dl class="kv">
                    <dt>{{ t('ins_c_copay') }}</dt><dd dir="ltr">{{ form.copay_percent }}%</dd>
                    <dt>{{ t('ins_c_period') }}</dt><dd dir="ltr">{{ form.starts_on }} → {{ form.ends_on || t('ins_c_open_ended') }}</dd>
                    <dt>{{ t('ins_c_lines') }}</dt><dd>{{ t('ins_cf_listed_n', { n: listed }) }}</dd>
                </dl>
                <button class="btn" type="submit" style="width:100%;margin-top:16px" :disabled="form.processing"><Icon name="check" size="sm" />{{ editing ? t('save_changes') : t('save') }}</button>
            </Card>
        </div>
    </form>
</template>
