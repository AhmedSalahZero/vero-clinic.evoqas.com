<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ rows: Array, filters: Object, tabs: Array, currency: String });
const { t, nm } = useT();
const f = reactive({ ...props.filters });
const apply = () => router.get('/auditor/ledger', { from: f.from || undefined, to: f.to || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const qs = () => `?from=${props.filters.from}&to=${props.filters.to}`;
</script>

<template>
    <Head :title="t('au_tab_ledger')" />
    <PageHeader :title="t('au_title')" :subtitle="t('au_sub')">
        <ExportButtons />
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="ledger" />

    <form class="toolbar" @submit.prevent="apply">
        <div class="fld"><label>{{ t('au_from') }}</label><input v-model="f.from" class="inp" type="date" dir="ltr" data-test="au-from"></div>
        <div class="fld"><label>{{ t('au_to') }}</label><input v-model="f.to" class="inp" type="date" dir="ltr" data-test="au-to"></div>
        <button class="btn" type="submit">{{ t('au_apply') }}</button>
    </form>

    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('au_col_name') }}</th><th class="num">{{ t('au_col_opening') }}</th><th class="num">{{ t('au_col_debit') }}</th><th class="num">{{ t('au_col_credit') }}</th><th class="num">{{ t('au_col_closing') }}</th></tr></thead>
        <tbody>
            <tr v-for="r in rows" :key="r.code" class="rowlink" data-test="au-account" @click="router.visit(`/auditor/ledger/${r.code}${qs()}`)">
                <td><Link :href="`/auditor/ledger/${r.code}${qs()}`" class="b" dir="ltr" style="text-align:start" @click.stop>{{ r.code }}</Link> {{ nm(r) }}</td>
                <td class="num" dir="ltr">{{ r.opening ? money(r.opening) : '' }}</td><td class="num" dir="ltr">{{ r.debit ? money(r.debit) : '' }}</td>
                <td class="num" dir="ltr">{{ r.credit ? money(r.credit) : '' }}</td><td class="num" dir="ltr"><b>{{ money(r.closing) }}</b></td>
            </tr>
            <tr v-if="!rows.length"><td colspan="5" class="mute" style="text-align:center;padding:32px">{{ t('au_none') }}</td></tr>
        </tbody>
    </table></div>
</template>
