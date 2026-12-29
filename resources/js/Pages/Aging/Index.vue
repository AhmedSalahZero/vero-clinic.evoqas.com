<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ report: Object, tab: String, currency: String, insurance: Boolean });
const { t, nm } = useT();

const tabs = () => ['patients', ...(props.insurance ? ['insurers'] : []), 'suppliers'];
const go = (k) => router.get('/aging', { tab: k }, { preserveScroll: true, preserveState: true, replace: true });
const href = (id) => (props.tab === 'patients' ? `/patients/${id}` : props.tab === 'insurers' ? `/insurers/${id}` : `/suppliers/${id}`);
const colour = { current: 'ok', d1_30: 'info', d31_60: 'warn', d61_90: 'warn2', over_90: 'bad' };
</script>

<template>
    <Head :title="t('ag_title')" />
    <PageHeader :title="t('ag_title')" :subtitle="t('ag_sub')">
        <ExportButtons />
    </PageHeader>

    <div class="chips" style="margin-bottom:12px"><button v-for="k in tabs()" :key="k" type="button" class="chip" :class="{ on: tab === k }" :data-test="'ag-tab-' + k" @click="go(k)">{{ t('ag_tab_' + k) }}</button></div>

    <div class="ag-bands">
        <div v-for="b in report.buckets" :key="b" class="ag-band" :class="'c-' + colour[b]" :data-test="'ag-band-' + b">
            <span class="ag-l">{{ t('ag_band_' + b) }}</span>
            <b class="ag-v" dir="ltr">{{ money(report.totals[b]) }}</b>
        </div>
    </div>

    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('ag_party') }}</th><th v-for="b in report.buckets" :key="b" class="num">{{ t('ag_band_' + b) }}</th><th class="num">{{ t('ag_total') }}</th></tr></thead>
        <tbody>
            <tr v-for="r in report.rows" :key="r.party.id" data-test="ag-row">
                <td><Link :href="href(r.party.id)" class="b" data-test="ag-party">{{ nm(r.party) }}</Link></td>
                <td v-for="b in report.buckets" :key="b" class="num" dir="ltr" :class="{ ['t-' + colour[b]]: r.buckets[b] > 0 }">{{ r.buckets[b] ? money(r.buckets[b]) : '' }}</td>
                <td class="num" dir="ltr"><b>{{ money(r.total) }}</b></td>
            </tr>
            <tr v-if="!report.rows.length"><td :colspan="report.buckets.length + 2" class="mute" style="text-align:center;padding:32px" data-test="ag-none">{{ t('ag_none') }}</td></tr>
            <tr class="ag-sum"><td><b>{{ t('ag_total') }}</b> <span class="mute">{{ currency }}</span></td><td v-for="b in report.buckets" :key="b" class="num" dir="ltr"><b>{{ money(report.totals[b]) }}</b></td><td class="num" dir="ltr"><b data-test="ag-total">{{ money(report.total) }}</b></td></tr>
        </tbody>
    </table></div>

    <p class="mt"><span class="bd nodot" :class="Math.abs(report.difference) < 0.005 ? 'ok' : 'bad'" data-test="ag-status">{{ Math.abs(report.difference) < 0.005 ? t('ag_agree') : t('ag_differs', { n: money(Math.abs(report.difference)) }) }}</span>
        <span class="mute" style="margin-inline-start:10px" dir="ltr">{{ t('ag_as_of', { date: report.as_of }) }}</span></p>
</template>

<style scoped>
.ag-bands { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-bottom: 14px; }
.ag-band { border-radius: 12px; padding: 12px 14px; border: 1px solid var(--line, #ddd); border-inline-start-width: 5px; background: var(--card, #fff); display: flex; flex-direction: column; gap: 4px; }
.ag-l { font-size: .85em; color: var(--mute, #777); }
.ag-v { font-size: 1.25em; }
.c-ok { border-inline-start-color: #2e9e6b; }
.c-info { border-inline-start-color: #3b82c4; }
.c-warn { border-inline-start-color: #e0a526; }
.c-warn2 { border-inline-start-color: #e0702a; }
.c-bad { border-inline-start-color: #d64545; }
.t-ok { color: #2e9e6b; } .t-info { color: #3b82c4; } .t-warn { color: #b8860b; } .t-warn2 { color: #d2601a; } .t-bad { color: #d64545; font-weight: 700; }
.ag-sum td { border-top: 2px solid var(--line, #999); }
</style>
