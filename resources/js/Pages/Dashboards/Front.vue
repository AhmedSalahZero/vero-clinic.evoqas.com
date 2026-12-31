<script setup>
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Attention from '@/Components/Dash/Attention.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// The front desk: who is here, who is waiting, who has to pay.
const props = defineProps({ d: Object });
const { t, pn } = useT();
const quick = [['users', 'db_q_patient', '/patients'], ['calendar', 'db_q_book', '/appointments'], ['receipt', 'db_q_invoice', '/invoices'], ['cash', 'db_q_pay', '/cashier']];
</script>

<template>
    <div class="tiles" data-tiles>
        <Tile :label="t('db_f_arrived')" :value="d.tiles.arrived.value" icon="users" color="blue" data-tile="arrived" />
        <Tile :label="t('db_f_later')" :value="d.tiles.later.value" icon="calendar" color="teal" data-tile="later" />
        <Tile :label="t('db_f_topay')" :value="d.tiles.to_pay.value" icon="cash" color="amber" data-tile="to_pay" />
        <Tile :label="t('db_f_unpaid')" :value="d.tiles.unpaid.value" icon="receipt" color="red" :note="money(d.tiles.unpaid.amount)" data-tile="unpaid" />
    </div>

    <div class="grid g-21">
        <Card :title="t('db_c_queue')" acc="blue" pad0 data-card="queue">
            <div class="tw"><table class="tbl dense">
                <thead><tr><th>{{ t('db_col_arrived') }}</th><th>{{ t('db_col_patient') }}</th><th>{{ t('db_col_doctor') }}</th><th>{{ t('db_col_status') }}</th></tr></thead>
                <tbody>
                    <tr v-for="q in d.queue" :key="q.id" data-queue-row>
                        <td class="num" dir="ltr">{{ q.arrived }}</td><td><b>{{ pn(q.patient) }}</b><div class="xs mute" dir="ltr">{{ q.patient.code }}</div></td><td>{{ q.doctor }}</td>
                        <td><span class="bd nodot" :class="q.wait !== null && q.wait > d.long_wait ? 'bad' : q.status === 'billing' ? 'warn' : 'mute'" data-status>{{ t('db_st_' + q.status) }}</span><span v-if="q.wait !== null" class="xs mute" dir="ltr" data-wait> {{ q.wait }}′</span></td>
                    </tr>
                    <tr v-if="!d.queue.length"><td colspan="4" class="mute" style="text-align:center;padding:20px" data-none>{{ t('db_queue_empty') }}</td></tr>
                </tbody>
            </table></div>
        </Card>
        <Card :title="t('db_c_quick')" acc="teal" data-card="quick">
            <div class="col"><Link v-for="[icon, key, href] in quick" :key="key" :href="href" class="btn line" style="justify-content:flex-start"><Icon :name="icon" size="sm" />{{ t(key) }}</Link></div>
        </Card>
    </div>
    <div class="mt"><Attention :items="d.attention" /></div>
</template>

