<script setup>
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Attention from '@/Components/Dash/Attention.vue';
import TrendChart from '@/Components/Charts/TrendChart.vue';
import { useT } from '@/composables/useT';
import { money, moneyIn } from '@/lib/format';
import { monthLabel } from '@/lib/dash';

// The accountant: the position of the books and the month-end checklist.
const props = defineProps({ d: Object });
const { t, isAr } = useT();
const done = () => props.d.checklist.filter((c) => c.done).length;
const labels = () => props.d.cash_trend.map((r) => monthLabel(r.month, isAr() ? 'ar' : 'en'));
const series = () => [{ name: t('db_t_cash'), data: props.d.cash_trend.map((r) => r.amount), color: 'var(--c2)' }];
</script>

<template>
    <div class="tiles" data-tiles>
        <Tile :label="t('db_t_cash')" :value="money(d.tiles.cash.value)" icon="wallet" color="violet" data-tile="cash" />
        <Tile :label="t('db_t_receivables')" :value="money(d.tiles.receivables.value)" icon="clock" color="amber" :note="t('db_t_rec_note', { n: moneyIn(d.tiles.receivables.insurers) })" data-tile="receivables" />
        <Tile :label="t('db_a_payables')" :value="money(d.tiles.payables.value)" icon="truck" color="red" data-tile="payables" />
        <Tile :label="t('db_a_vat')" :value="money(d.tiles.vat.value)" icon="percent" color="teal" :note="d.tiles.vat.value < 0 ? t('db_a_vat_ours') : ''" data-tile="vat" />
        <Tile :label="t('db_a_profit')" :value="money(d.tiles.profit.value)" icon="trend" color="green" :note="d.tiles.profit.one_branch ? t('st_no_branch_note') : ''" data-tile="profit" />
    </div>

    <div class="grid g-21">
        <Card :title="t('db_c_checklist', { month: d.month })" acc="green" data-card="checklist">
            <div class="col" style="gap:2px">
                <div v-for="c in d.checklist" :key="c.key" class="row" data-check :data-done="c.done ? 1 : 0" style="padding:9px 4px;border-bottom:1px solid var(--line)">
                    <Icon :name="c.done ? 'check' : 'clock'" size="sm" :style="{ color: c.done ? 'var(--green)' : 'var(--amber)' }" /><span :class="c.done ? 'mute' : 'b'">{{ t('db_ck_' + c.key) }}</span>
                </div>
            </div>
            <div class="small mute" style="margin-top:8px" data-progress>{{ t('db_ck_progress', { done: done(), total: d.checklist.length }) }}</div>
            <Link href="/month-end" class="btn line sm" style="margin-top:8px">{{ t('db_open_monthend') }}</Link>
        </Card>
        <Card :title="t('db_c_cash6')" acc="teal" data-card="cash"><TrendChart :labels="labels()" :series="series()" area :title="t('db_c_cash6')" /></Card>
    </div>

    <div class="grid g2 mt">
        <Card :title="t('db_c_recent')" acc="blue" pad0 data-card="recent">
            <div class="tw"><table class="tbl dense"><tbody>
                <tr v-for="e in d.recent" :key="e.id" data-entry><td><b dir="ltr">{{ e.number }}</b><div class="xs mute" dir="ltr">{{ e.date }}</div></td><td>{{ e.memo }}</td><td class="num" dir="ltr">{{ money(e.amount) }}</td></tr>
                <tr v-if="!d.recent.length"><td class="mute" style="text-align:center;padding:20px">{{ t('db_none_yet') }}</td></tr>
            </tbody></table></div>
        </Card>
        <Attention :items="d.attention" />
    </div>
</template>
