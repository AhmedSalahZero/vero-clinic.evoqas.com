<script setup>
import { computed } from 'vue';
import Card from '@/Components/Card.vue';
import TrendChart from '@/Components/Charts/TrendChart.vue';
import BarChart from '@/Components/Charts/BarChart.vue';
import Donut from '@/Components/Charts/Donut.vue';
import HBars from '@/Components/Charts/HBars.vue';
import HeatMap from '@/Components/Charts/HeatMap.vue';
import { useT } from '@/composables/useT';
import { moneyAbs as money } from '@/lib/format';
import { compact } from '@/lib/charts';
import { deltaText, deltaTone, monthLabel } from '@/lib/dash';

// One block of an analysis report: a row of figures, a chart or a table. The server decides what is in the report; this only draws it.
const props = defineProps({ block: { type: Object, required: true } });
const { t, nm, isAr } = useT();

const num = (v) => money(Math.round(Number(v) * 10) / 10);                  // thousands commas, one decimal at most (the shared formatter)
/** A figure in the way its kind asks for; nothing is shown as a dash. */
const fmt = (v, kind) => {
    if (v === null || v === undefined) return '—';
    if (kind === 'money') return money(v);
    if (kind === 'percent') return `${num(v)}%`;
    if (kind === 'minutes') return `${num(v)} ${t('an_u_min')}`;
    if (kind === 'hours') return `${num(v)} ${t('an_u_hours')}`;
    if (kind === 'days') return `${num(v)} ${t('an_u_days')}`;

    return num(v);
};
const cellText = (col, row) => {
    const v = row[col.key];
    if (col.type === 'name') return nm(row);
    if (col.type === 'kind') return t('an_k_' + v);
    if (col.type === 'department') return t('em_dep_' + v);
    if (col.type === 'retention') return t('an_r_' + v);
    if (col.type === 'mixed') return fmt(v, row.kind);
    if (col.type === 'text' || col.type === 'date') return v ?? '—';

    return fmt(v, col.type);
};
const isNumber = (col) => !['text', 'name', 'kind', 'department', 'retention', 'date'].includes(col.type);
const lang = () => (isAr() ? 'ar' : 'en');
const label = (l) => (l === 'unknown' ? t('an_i_unknown') : l);

const series = computed(() => (props.block.series || []).map((s) => ({ name: t('an_s_' + s.key), data: s.data })));
const labels = computed(() => (props.block.labels || []).map((l) => (/^\d{4}-\d{2}$/.test(l) && props.block.type === 'trend' ? monthLabel(l, lang()) : label(l))));
const items = computed(() => (props.block.items || []).map((i) => ({ name: i.key ? t('an_i_' + i.key) : i.label, value: i.value })));
const kindFmt = computed(() => (props.block.kind ? (v) => fmt(v, props.block.kind) : compact));
const days = computed(() => [0, 1, 2, 3, 4, 5, 6].map((d) => t('an_wd_' + d)));
const donutTotal = computed(() => compact((props.block.items || []).reduce((a, i) => a + (i.value || 0), 0)));
const hbars = computed(() => (props.block.items || []).map((i) => ({ name: i.label, value: i.value })));
const emptyTable = computed(() => props.block.type === 'table' && !props.block.rows.length);
</script>

<template>
    <div v-if="block.type === 'kpis'" class="tiles" data-block="kpis">
        <div v-for="k in block.items" :key="k.key" class="tile t-blue" :data-kpi="k.key">
            <div class="l">{{ t('an_f_' + k.key) }}</div>
            <div class="v" dir="ltr">{{ fmt(k.value, k.kind) }}</div>
            <div class="d" :class="deltaTone(k.delta, k.less_is_better)" data-delta>
                <template v-if="k.delta !== null">{{ deltaText(k.delta) }} · </template><span v-if="k.prior !== null" class="mute" dir="ltr">{{ t('an_before') }}: {{ fmt(k.prior, k.kind) }}</span><span v-else-if="k.delta === null && k.prior === null" class="mute">{{ t('an_no_compare') }}</span>
            </div>
        </div>
    </div>

    <Card v-else :title="t('an_b_' + block.key)" :data-block="block.type" :data-key="block.key" style="margin-bottom:16px">
        <TrendChart v-if="block.type === 'trend'" :labels="labels" :series="series" :format="kindFmt" :title="t('an_b_' + block.key)" />
        <BarChart v-else-if="block.type === 'bars'" :labels="labels" :series="series" :stacked="block.stacked" :format="kindFmt" :raw-labels="!!block.free_labels || block.key === 'age_groups'" :title="t('an_b_' + block.key)" />
        <Donut v-else-if="block.type === 'donut'" :items="items" :center="donutTotal" :format="kindFmt" :title="t('an_b_' + block.key)" />
        <HBars v-else-if="block.type === 'hbars'" :items="hbars" :format="kindFmt" :empty="t('an_empty')" />
        <HeatMap v-else-if="block.type === 'heat'" :hours="block.hours" :data="block.data" :days="days" />

        <div v-else-if="block.type === 'table'" class="tw" style="margin:-4px">
            <table class="tbl dense">
                <thead><tr><th v-for="c in block.columns" :key="c.key" :class="{ num: isNumber(c) }">{{ t('an_c_' + c.key) }}</th></tr></thead>
                <tbody>
                    <tr v-for="(r, i) in block.rows" :key="i" data-row>
                        <td v-for="c in block.columns" :key="c.key" :class="{ num: isNumber(c) }" :dir="isNumber(c) ? 'ltr' : null">{{ cellText(c, r) }}</td>
                    </tr>
                    <tr v-if="emptyTable"><td :colspan="block.columns.length" class="mute" style="text-align:center;padding:20px" data-empty>{{ t('an_empty') }}</td></tr>
                </tbody>
            </table>
        </div>
    </Card>
</template>
