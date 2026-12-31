<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ services: Object, filters: Object, categories: Array, counts: Object, currency: String, vat_on: Boolean, vat_rate: Number });
const { t, nm } = useT();

const f = reactive({ q: props.filters.q, category: props.filters.category });
let timer;
const refresh = () => router.get('/services', { q: f.q || undefined, category: f.category || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (k) => { f.category = k === 'all' ? '' : k; refresh(); };
const on = (k) => (k === 'all' ? !f.category : f.category === k);

const toggle = (s) => router.patch(`/services/${s.id}/toggle-active`, { on: !s.is_active }, { preserveScroll: true });
</script>

<template>
    <Head :title="t('sv_title')" />
    <PageHeader :title="t('sv_title')" :subtitle="t('sv_sub')">
        <Link href="/imports/services" class="btn line" data-act="import"><Icon name="download" size="sm" />{{ t('im_import') }}</Link>
        <Link href="/services/create" class="btn"><Icon name="plus" size="sm" />{{ t('sv_new') }}</Link>
    </PageHeader>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('sv_search')" :aria-label="t('sv_search')" @input="typing"></div>
        <div class="chips">
            <button type="button" class="chip" :class="{ on: on('all') }" @click="pick('all')">{{ t('sv_f_all') }} <span class="n">{{ counts.all }}</span></button>
            <button v-for="c in categories" :key="c" type="button" class="chip" :class="{ on: on(c) }" @click="pick(c)">{{ t('sv_cat_' + c) }} <span class="n">{{ counts[c] }}</span></button>
        </div>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('sv_col_service') }}</th><th>{{ t('sv_col_category') }}</th><th class="num">{{ t('sv_col_duration') }}</th>
                <th class="num">{{ t('sv_col_price') }} ({{ currency }})</th><th class="num">{{ t('sv_col_cost') }}</th><th class="num">{{ t('sv_col_margin') }}</th>
                <th v-if="vat_on">{{ t('sv_col_vat') }}</th><th></th>
            </tr></thead>
            <tbody>
                <tr v-for="s in services.data" :key="s.id" :class="{ 'is-off': !s.is_active }">
                    <td><span class="b">{{ nm(s) }}</span> <span v-if="!s.is_active" class="bd mute nodot">{{ t('sv_inactive') }}</span>
                        <div class="xs mute" dir="ltr">{{ s.code }}</div></td>
                    <td><span class="bd mute nodot">{{ t('sv_cat_' + s.category) }}</span></td>
                    <td class="num" dir="ltr">{{ t('sv_min', { n: s.duration_minutes }) }}</td>
                    <td class="num" dir="ltr"><b>{{ money(s.price) }}</b></td>
                    <td class="num" dir="ltr">{{ s.cost === null ? '—' : money(s.cost) }}</td>
                    <td class="num" dir="ltr"><span v-if="s.margin === null">—</span><span v-else :class="{ pos: s.margin > 50 }">{{ s.margin }}%</span></td>
                    <td v-if="vat_on"><span v-if="s.taxable" class="bd warn nodot" dir="ltr">{{ vat_rate }}%</span><span v-else class="faint">{{ t('sv_exempt') }}</span></td>
                    <td class="num" style="white-space:nowrap">
                        <Link :href="`/services/${s.id}/edit`" class="btn line sm">{{ t('edit') }}</Link>
                        <button class="btn line sm" type="button" @click="toggle(s)">{{ s.is_active ? t('sv_switch_off') : t('sv_switch_on') }}</button>
                    </td>
                </tr>
                <tr v-if="!services.data.length"><td :colspan="vat_on ? 8 : 7" class="mute" style="text-align:center;padding:32px">
                    <template v-if="counts.all">{{ t('sv_none_found') }}</template><template v-else>{{ t('sv_none') }}<div class="small">{{ t('sv_none_hint') }}</div></template></td></tr>
            </tbody>
        </table>
        <Pager :data="services" />
    </div>
</template>
