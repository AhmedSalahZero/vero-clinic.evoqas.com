<script setup>
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Attention from '@/Components/Dash/Attention.vue';
import HBars from '@/Components/Charts/HBars.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// The branch manager: today in the branch.
const props = defineProps({ d: Object });
const { t, nm, pn } = useT();
const methods = () => Object.entries(props.d.tiles.collected.by_method).map(([k, v]) => `${t('db_m_' + k)} ${money(v)}`).join(' · ');
const util = () => props.d.utilization.map((x) => ({ name: x.name, value: x.percent ?? 0 }));
</script>

<template>
    <div class="row" style="gap:8px;margin-bottom:14px"><Link href="/appointments" class="btn line sm"><Icon name="calendar" size="sm" />{{ t('db_open_appts') }}</Link><Link href="/queue" class="btn line sm"><Icon name="clock" size="sm" />{{ t('db_open_queue') }}</Link></div>

    <div class="tiles" data-tiles>
        <Tile :label="t('db_b_appointments')" :value="d.tiles.appointments.value" icon="calendar" color="blue" :note="t('db_b_done', { n: d.tiles.appointments.done, m: d.tiles.appointments.noshow })" data-tile="appointments" />
        <Tile :label="t('db_b_waiting')" :value="d.tiles.waiting.value" icon="clock" color="amber" :note="t('db_b_avg_wait', { n: d.tiles.waiting.avg_wait })" data-tile="waiting" />
        <Tile :label="t('db_b_revenue')" :value="money(d.tiles.revenue.value)" icon="dollar" color="green" data-tile="revenue" />
        <Tile :label="t('db_b_collected')" :value="money(d.tiles.collected.value)" icon="cash" color="teal" :note="methods()" data-tile="collected" />
        <Tile :label="t('db_b_unpaid')" :value="d.tiles.unpaid.value" icon="receipt" color="red" :note="t('db_b_unpaid_note', { amount: money(d.tiles.unpaid.amount) })" data-tile="unpaid" />
    </div>

    <div class="grid g-32">
        <Card :title="t('db_c_schedule')" acc="blue" pad0 data-card="schedule">
            <div class="tw"><table class="tbl dense"><tbody>
                <tr v-for="a in d.schedule" :key="a.id" data-appt>
                    <td class="num" dir="ltr">{{ a.time }}</td><td><b>{{ pn(a.patient) }}</b><div class="xs mute">{{ a.doctor }}<span v-if="a.service"> · {{ nm(a.service) }}</span></div></td>
                    <td><span class="bd nodot" :class="a.status === 'inconsult' ? 'info' : a.status === 'arrived' ? 'ok' : 'mute'">{{ t('db_st_' + a.status) }}</span></td>
                </tr>
                <tr v-if="!d.schedule.length"><td class="mute" style="text-align:center;padding:20px" data-none>{{ t('db_no_appts') }}</td></tr>
            </tbody></table></div>
        </Card>
        <Card :title="t('db_c_util')" acc="violet" data-card="utilization"><HBars :items="util()" :format="(v) => v + '%'" :empty="t('db_none_yet')" /><div class="hint" style="margin-top:8px">{{ t('db_util_note') }}</div></Card>
    </div>

    <div class="mt"><Attention :items="d.attention" /></div>
</template>
