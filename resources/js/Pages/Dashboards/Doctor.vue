<script setup>
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import BarChart from '@/Components/Charts/BarChart.vue';
import { useT } from '@/composables/useT';
import { money, moneyIn } from '@/lib/format';
import { monthLabel } from '@/lib/dash';

// The doctor: my day and my earnings.
const props = defineProps({ d: Object });
const { t, nm, pn, isAr } = useT();
const labels = () => props.d.earnings.map((e) => monthLabel(e.month, isAr() ? 'ar' : 'en'));
const series = () => [{ name: t('db_d_earnings'), data: props.d.earnings.map((e) => e.amount), color: 'var(--c3)' }];
</script>

<template>
    <div class="tiles" data-tiles>
        <Tile :label="t('db_d_patients')" :value="d.tiles.patients.value" icon="users" color="blue" :note="t('db_d_seen', { n: d.tiles.patients.seen })" data-tile="patients" />
        <Tile :label="t('db_d_consult')" :value="d.tiles.consult.value === null ? '—' : t('db_d_min', { n: d.tiles.consult.value })" icon="clock" color="teal" data-tile="consult" />
        <Tile :label="t('db_d_results')" :value="d.tiles.results.value" icon="flask" color="amber" :note="t('db_d_results_note', { l: d.tiles.results.lab, i: d.tiles.results.imaging })" data-tile="results" />
        <Tile :label="t('db_d_earnings')" :value="money(d.tiles.earnings.value)" icon="wallet" color="green" :note="t('db_d_owed', { amount: moneyIn(d.tiles.earnings.owed) }) + ' · ' + t('db_d_waiting', { amount: moneyIn(d.tiles.earnings.waiting) })" data-tile="earnings" />
    </div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('db_c_next')" acc="blue" data-card="next">
                <div v-if="d.next" class="row wrap" style="gap:14px" data-next>
                    <div style="flex:1;min-width:200px"><div style="font-size:19px;font-weight:700">{{ pn(d.next.patient) }}</div>
                        <div class="mute small"><span dir="ltr">{{ d.next.time }}</span><span v-if="d.next.service"> · {{ nm(d.next.service) }}</span> · {{ t('db_st_' + d.next.status) }}</div></div>
                    <Link href="/queue" class="btn"><Icon name="steth" size="sm" />{{ t('db_start') }}</Link>
                </div>
                <div v-else class="mute small" data-no-next>{{ t('db_no_next') }}</div>
            </Card>
            <Card :title="t('db_c_myschedule')" acc="teal" pad0 data-card="schedule">
                <div class="tw"><table class="tbl dense"><tbody>
                    <tr v-for="a in d.schedule" :key="a.id" data-appt><td class="num" dir="ltr">{{ a.time }}</td><td><b>{{ pn(a.patient) }}</b><div class="xs mute">{{ a.service ? nm(a.service) : '' }}</div></td>
                        <td><span class="bd nodot" :class="a.status === 'done' ? 'ok' : a.status === 'inconsult' ? 'info' : 'mute'">{{ t('db_st_' + a.status) }}</span></td></tr>
                    <tr v-if="!d.schedule.length"><td class="mute" style="text-align:center;padding:20px">{{ t('db_no_appts') }}</td></tr>
                </tbody></table></div>
            </Card>
        </div>
        <Card :title="t('db_c_earn6')" acc="green" data-card="earnings"><BarChart :labels="labels()" :series="series()" :title="t('db_c_earn6')" /></Card>
    </div>
</template>
