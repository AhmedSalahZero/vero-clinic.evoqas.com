<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Attention from '@/Components/Dash/Attention.vue';
import TrendChart from '@/Components/Charts/TrendChart.vue';
import Donut from '@/Components/Charts/Donut.vue';
import HBars from '@/Components/Charts/HBars.vue';
import { useT } from '@/composables/useT';
import { money, moneyIn } from '@/lib/format';
import { compact } from '@/lib/charts';
import { deltaText, monthLabel } from '@/lib/dash';

// The owner: how the business is doing — revenue, profit, visits, cash, what is owed, the trend, who and what earns, where the money goes.
const props = defineProps({ d: Object });
const { t, nm, isAr } = useT();

const vs = computed(() => t(props.d.period === 'ytd' ? 'db_vs_last_year' : 'db_vs_last_month'));
const note = (x) => deltaText(x.delta, vs.value) || t('db_no_compare');
const choose = (p) => router.get('/dashboard', { period: p }, { preserveState: true, preserveScroll: true, replace: true });
const trendLabels = computed(() => props.d.trend.map((r) => monthLabel(r.month, isAr() ? 'ar' : 'en')));
const series = computed(() => [{ name: t('db_series_revenue'), data: props.d.trend.map((r) => r.revenue), color: 'var(--c1)' }, { name: t('db_series_profit'), data: props.d.trend.map((r) => r.profit), color: 'var(--c3)' }]);
const services = computed(() => props.d.by_service.filter((s) => s.amount > 0).map((s) => ({ name: nm(s), value: s.amount })));
const doctors = computed(() => props.d.top_doctors.map((x) => ({ name: x.name, value: x.revenue })));
const payers = computed(() => [{ name: t('db_payer_patient'), value: props.d.payer_mix.patient }, { name: t('db_payer_insurer'), value: props.d.payer_mix.insurer }]);
const goes = computed(() => props.d.money_goes.map((g) => ({ name: t('db_goes_' + g.key), value: g.amount })));
const insurerShare = computed(() => { const p = props.d.payer_mix; const tot = p.patient + p.insurer; return tot > 0 ? Math.round((p.insurer / tot) * 100) + '%' : '—'; });
</script>

<template>
    <div class="chips" style="margin-bottom:14px" data-period>
        <button type="button" class="chip" :class="{ on: d.period === 'month' }" data-period-btn="month" @click="choose('month')">{{ t('db_period_month') }}</button>
        <button type="button" class="chip" :class="{ on: d.period === 'ytd' }" data-period-btn="ytd" @click="choose('ytd')">{{ t('db_period_ytd') }}</button>
    </div>

    <div class="tiles" data-tiles>
        <Tile :label="t('db_t_revenue')" :value="money(d.tiles.revenue.value)" icon="dollar" color="blue" :note="note(d.tiles.revenue)" data-tile="revenue" />
        <Tile :label="t('db_t_profit')" :value="money(d.tiles.profit.value)" icon="trend" color="green" :note="[d.tiles.profit.margin !== null && t('db_t_margin', { n: moneyIn(d.tiles.profit.margin) }), d.tiles.profit.one_branch && t('st_no_branch_note')].filter(Boolean).join(' · ')" data-tile="profit" />
        <Tile :label="t('db_t_visits')" :value="d.tiles.visits.value" icon="users" color="teal" :note="note(d.tiles.visits)" data-tile="visits" />
        <Tile :label="t('db_t_cash')" :value="money(d.tiles.cash.value)" icon="wallet" color="violet" :note="t('db_t_cash_note')" data-tile="cash" />
        <Tile :label="t('db_t_receivables')" :value="money(d.tiles.receivables.value)" icon="clock" color="amber" :note="t('db_t_rec_note', { n: moneyIn(d.tiles.receivables.insurers) })" data-tile="receivables" />
        <Tile :label="t('db_t_noshow')" :value="d.tiles.noshow.value === null ? '—' : d.tiles.noshow.value + '%'" icon="calendar" color="pink" :note="d.tiles.noshow.before === null ? '' : t('db_t_noshow_note', { n: d.tiles.noshow.before })" data-tile="noshow" />
    </div>

    <div class="grid g-21">
        <Card :title="t('db_c_trend')" acc="blue" data-card="trend"><TrendChart :labels="trendLabels" :series="series" area :title="t('db_c_trend')" /></Card>
        <Card :title="t('db_c_service')" acc="teal" data-card="service"><Donut :items="services" :center="compact(d.tiles.revenue.value)" :sub="t('db_t_revenue')" :format="compact" :title="t('db_c_service')" /></Card>
    </div>

    <div class="grid g3 mt">
        <Card :title="t('db_c_doctors')" acc="violet" data-card="doctors"><HBars :items="doctors" :empty="t('db_none_yet')" /></Card>
        <Card :title="t('db_c_payers')" acc="green" data-card="payers"><Donut :items="payers" :center="insurerShare" :sub="t('db_payer_insurer')" :format="compact" :title="t('db_c_payers')" /></Card>
        <Attention :items="d.attention" />
    </div>

    <Card :title="t('db_c_money')" acc="red" class="mt" data-card="money"><HBars :items="goes" :empty="t('db_none_yet')" /></Card>
</template>
