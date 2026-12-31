<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ account: Object, filters: Object, branch: { type: Object, default: null }, opening: Number, rows: Array, closing: Number, truncated: Boolean, limit: Number, tabs: Array, currency: String });
const { t, nm } = useT();
const f = reactive({ ...props.filters });
const apply = () => router.get(`/auditor/ledger/${props.account.code}`, { from: f.from || undefined, to: f.to || undefined, branch: props.filters.branch || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const party = (r) => (r.source?.party ? nm(r.source.party) : '');
</script>

<template>
    <Head :title="account.code" />
    <PageHeader :title="`${account.code} · ${nm(account)}`" :subtitle="t('au_type_' + account.type)">
        <ExportButtons />
        <Link :href="`/auditor/ledger?from=${filters.from}&to=${filters.to}`" class="btn line">{{ t('au_back_ledger') }}</Link>
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="ledger" />

    <form class="toolbar" @submit.prevent="apply">
        <div class="fld"><label>{{ t('au_from') }}</label><input v-model="f.from" class="inp" type="date" dir="ltr" data-test="au-from"></div>
        <div class="fld"><label>{{ t('au_to') }}</label><input v-model="f.to" class="inp" type="date" dir="ltr" data-test="au-to"></div>
        <button class="btn" type="submit">{{ t('au_apply') }}</button>
    </form>

    <p v-if="branch" class="note" data-test="au-branch">{{ t('st_branch') }}: {{ nm(branch) }}</p>
    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('au_col_date') }}</th><th>{{ t('au_col_no') }}</th><th>{{ t('au_col_note') }}</th><th>{{ t('au_col_source') }}</th><th class="num">{{ t('au_col_debit') }}</th><th class="num">{{ t('au_col_credit') }}</th><th class="num">{{ t('au_col_balance') }}</th></tr></thead>
        <tbody>
            <tr><td colspan="6"><b>{{ t('au_opening_line') }}</b></td><td class="num" dir="ltr" data-test="au-opening"><b>{{ money(opening) }}</b></td></tr>
            <tr v-for="r in rows" :key="r.entry_id + '-' + r.balance + '-' + r.debit + '-' + r.credit" data-test="au-move">
                <td dir="ltr">{{ r.date }}</td>
                <td><Link :href="`/auditor/journal/${r.entry_id}`" class="b" dir="ltr">{{ r.number }}</Link></td>
                <td>{{ r.memo }}</td>
                <td>{{ t('au_kind_' + (r.source?.kind ?? 'other')) }}<template v-if="r.source?.number"> <Link v-if="r.source.url" :href="r.source.url" class="b" dir="ltr">{{ r.source.number }}</Link><span v-else dir="ltr">{{ r.source.number }}</span></template>
                    <div v-if="party(r)" class="xs mute">{{ party(r) }}</div></td>
                <td class="num" dir="ltr">{{ r.debit ? money(r.debit) : '' }}</td><td class="num" dir="ltr">{{ r.credit ? money(r.credit) : '' }}</td><td class="num" dir="ltr">{{ money(r.balance) }}</td>
            </tr>
            <tr><td colspan="6"><b>{{ t('au_closing_line') }}</b></td><td class="num" dir="ltr" data-test="au-closing"><b>{{ money(closing) }}</b></td></tr>
        </tbody>
    </table></div>
    <p v-if="truncated" class="note mt" data-test="au-truncated">{{ t('au_truncated', { n: limit }) }}</p>
</template>
