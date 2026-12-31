<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import AnalysisBlock from '@/Components/Reports/AnalysisBlock.vue';
import { useT } from '@/composables/useT';

// An analysis report: pick the stretch and the branch, read the figures and charts, download them as Excel or print the page.
const props = defineProps({ report: Object, tabs: Array, filters: Object, branch_list: Array, today: String, currency: String });
const { t, nm } = useT();

const f = reactive({ from: props.filters.from, to: props.filters.to, branch: props.filters.branch });
const go = (extra = {}) => router.get(`/reports/${props.report.tab}`, { from: f.from, to: f.to, branch: f.branch || 'all', ...extra }, { preserveScroll: true, preserveState: true, replace: true });
const pad = (n) => String(n).padStart(2, '0');
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const preset = (k) => {
    const n = new Date(`${props.today}T12:00:00`);
    const y = n.getFullYear(), m = n.getMonth();
    const r = { month: [new Date(y, m, 1), n], last_month: [new Date(y, m - 1, 1), new Date(y, m, 0)], quarter: [new Date(y, Math.floor(m / 3) * 3, 1), n], year: [new Date(y, 0, 1), n], last_year: [new Date(y - 1, 0, 1), new Date(y - 1, 11, 31)] }[k];
    f.from = ymd(r[0]); f.to = ymd(r[1]);
    go();
};
const query = (extra = {}) => new URLSearchParams({ from: f.from, to: f.to, branch: f.branch || 'all', ...extra }).toString();
const url = () => `/reports/${props.report.tab}?${query({ export: 'xlsx' })}`;
const tabHref = (k) => `/reports/${k}?${query()}`;
const print = () => window.print();
</script>

<template>
    <Head :title="`${t('an_tab_' + report.tab)} — ${t('an_title')}`" />
    <PageHeader :title="t('an_tab_' + report.tab)" :subtitle="t('an_title')" class="no-print">
        <Link href="/reports" class="btn line"><Icon name="chevd" size="sm" />{{ t('an_back') }}</Link>
        <a :href="url()" class="btn line" data-act="excel"><Icon name="download" size="sm" />{{ t('an_excel') }}</a>
        <button type="button" class="btn line" data-act="print" @click="print"><Icon name="print" size="sm" />{{ t('an_print') }}</button>
    </PageHeader>

    <div class="chips no-print" style="margin-bottom:12px" data-tabs>
        <Link v-for="k in tabs" :key="k" :href="tabHref(k)" preserve-scroll preserve-state class="chip" :class="{ on: k === report.tab }" :data-tab="k">{{ t('an_tab_' + k) }}</Link>
    </div>

    <div class="card no-print" style="margin-bottom:16px" data-filters>
        <div class="row wrap" style="gap:10px;align-items:flex-end">
            <div class="fld"><label>{{ t('an_from') }}</label><input v-model="f.from" class="inp" name="from" type="date" :max="today" dir="ltr" @change="go()"></div>
            <div class="fld"><label>{{ t('an_to') }}</label><input v-model="f.to" class="inp" name="to" type="date" :max="today" dir="ltr" @change="go()"></div>
            <div v-if="branch_list.length > 1" class="fld"><label>{{ t('an_branch') }}</label>
                <select v-model="f.branch" class="inp" name="branch" @change="go()"><option value="">{{ t('an_all_branches') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select></div>
            <div class="chips"><button v-for="k in ['month', 'last_month', 'quarter', 'year', 'last_year']" :key="k" type="button" class="chip" :data-preset="k" @click="preset(k)">{{ t('an_preset_' + k) }}</button></div>
        </div>
        <div class="hint" style="margin-top:8px" data-vs>{{ t('an_vs', { from: report.prev.from, to: report.prev.to }) }}</div>
    </div>
    <p v-if="report.one_branch" class="mute" style="margin-bottom:12px" data-no-branch-note>{{ t('an_people_note') }}</p>

    <div class="print-only" style="margin-bottom:10px"><b>{{ t('an_tab_' + report.tab) }}</b> · <span dir="ltr">{{ report.from }} → {{ report.to }}</span></div>

    <AnalysisBlock v-for="(b, i) in report.blocks" :key="b.key + i" :block="b" />
</template>
