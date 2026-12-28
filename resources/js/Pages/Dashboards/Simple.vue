<script setup>
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Attention from '@/Components/Dash/Attention.vue';
import { useT } from '@/composables/useT';
import { moneyAbs as money } from '@/lib/format';

// The roles with a short page about their own work: nurse, cashier, lab technician, HR officer, auditor, pharmacist.
const props = defineProps({ d: Object });
const { t } = useT();
</script>

<template>
    <div v-if="d.kind === 'nurse'" class="tiles" data-tiles>
        <Tile :label="t('db_n_vitals')" :value="d.tiles.vitals.value" icon="activity" color="amber" data-tile="vitals" />
        <Tile :label="t('db_n_consult')" :value="d.tiles.consult.value" icon="steth" color="blue" data-tile="consult" />
        <Tile :label="t('db_n_today')" :value="d.tiles.today.value" icon="users" color="teal" data-tile="today" />
    </div>

    <div v-else-if="d.kind === 'cashier'" class="tiles" data-tiles>
        <Tile :label="t('db_k_shift')" :value="d.tiles.shift.value || t('db_k_none')" icon="cash" color="blue" :note="d.tiles.shift.since ? t('db_k_since', { time: d.tiles.shift.since }) : ''" data-tile="shift" />
        <Tile :label="t('db_k_took')" :value="money(d.tiles.took.value)" icon="wallet" color="green" data-tile="took" />
        <Tile :label="t('db_k_topay')" :value="d.tiles.to_pay.value" icon="clock" color="amber" data-tile="to_pay" />
        <Tile :label="t('db_f_unpaid')" :value="d.tiles.unpaid.value" icon="receipt" color="red" :note="money(d.tiles.unpaid.amount)" data-tile="unpaid" />
    </div>

    <div v-else-if="d.kind === 'lab'" class="tiles" data-tiles>
        <Tile :label="t('db_l_waiting')" :value="d.tiles.waiting.value" icon="flask" color="amber" :note="t('db_l_note', { l: d.tiles.waiting.lab, i: d.tiles.waiting.imaging })" data-tile="waiting" />
        <Tile :label="t('db_l_released')" :value="d.tiles.released.value" icon="check" color="green" data-tile="released" />
        <Tile :label="t('db_l_outside')" :value="d.tiles.outside.value" icon="truck" color="violet" data-tile="outside" />
    </div>

    <div v-else-if="d.kind === 'hr'" class="tiles" data-tiles>
        <Tile :label="t('db_h_people')" :value="d.tiles.people.value" icon="users" color="blue" data-tile="people" />
        <Tile :label="t('db_h_leave')" :value="d.tiles.leave.value" icon="calendar" color="amber" data-tile="leave" />
        <Tile :label="t('db_h_docs')" :value="d.tiles.documents.value" icon="clip" color="red" data-tile="documents" />
        <Tile :label="t('db_h_payroll', { month: d.tiles.payroll.month })" :value="t('db_h_status_' + (d.tiles.payroll.value || 'none'))" icon="wallet" color="green" data-tile="payroll" />
    </div>

    <div v-else-if="d.kind === 'auditor'" class="tiles" data-tiles>
        <Tile :label="t('db_u_checks')" :value="d.tiles.checks.value === 0 ? t('db_u_ok', { total: d.tiles.checks.total }) : t('db_u_bad', { n: d.tiles.checks.value, total: d.tiles.checks.total })" icon="scale" :color="d.tiles.checks.value === 0 ? 'green' : 'red'" data-tile="checks" />
    </div>

    <Card v-else-if="d.kind === 'pharmacist'" :title="t('db_p_title')" acc="green" data-card="pharmacist"><p class="mute" data-soon>{{ t('db_p_soon') }}</p></Card>

    <div class="mt"><Attention :items="d.attention" /></div>
</template>
