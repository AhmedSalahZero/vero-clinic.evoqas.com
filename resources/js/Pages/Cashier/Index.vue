<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ shift: Object, payments: Array, previous: Array, others: Array, denominations: Array, currency: String, is_manager: Boolean });
const { t, nm, pn } = useT();


// ── open a shift ──
const open = useForm({ opening_float: '' });
const openShift = () => open.post('/cashier/shifts', { preserveScroll: true, onSuccess: () => (open.opening_float = '') });

// ── close a shift: count the drawer ──
const closing = ref(null);                      // the shift being closed (with its totals)
const counts = reactive({});                    // denomination → how many
const total = ref('');                          // or the total typed
const notes = ref('');
const errors = ref({});
const busy = ref(false);
const counted = computed(() => {
    const byCount = props.denominations.reduce((s, d) => s + d * (Number(counts[d]) || 0), 0);
    return byCount > 0 ? byCount : Number(total.value) || 0;
});
const expected = computed(() => closing.value?.totals.expected ?? 0);
const variance = computed(() => Math.round((counted.value - expected.value) * 100) / 100);
const startClose = (s) => { closing.value = s; Object.keys(counts).forEach((k) => delete counts[k]); total.value = ''; notes.value = ''; errors.value = {}; };
const doClose = () => {
    busy.value = true;
    const rows = props.denominations.filter((d) => Number(counts[d]) > 0).map((d) => ({ d, n: Number(counts[d]) }));
    router.post(`/cashier/shifts/${closing.value.id}/close`, rows.length ? { counts: rows, notes: notes.value || null } : { counted_cash: total.value === '' ? null : total.value, notes: notes.value || null }, {
        preserveScroll: true, onError: (e) => (errors.value = e), onSuccess: () => (closing.value = null), onFinish: () => (busy.value = false),
    });
};
const badge = (m) => ({ cash: 'ok', card: 'info', wallet: 'teal', transfer: 'vio' }[m] ?? 'mute');
</script>

<template>
    <Head :title="t('cs_title')" />
    <PageHeader :title="t('cs_title')" :subtitle="t('cs_sub')">
        <button v-if="shift" type="button" class="btn red" @click="startClose(shift)"><Icon name="lock" size="sm" />{{ t('cs_close') }}</button>
    </PageHeader>

    <div v-if="!shift" class="grid g-21">
        <Card :title="t('cs_open_title')" acc="green">
            <p class="small mute" style="margin-bottom:12px">{{ t('cs_open_sub') }}</p>
            <form class="form" @submit.prevent="openShift" novalidate>
                <div class="fld"><label>{{ t('cs_float') }} ({{ currency }})</label><input v-model="open.opening_float" class="inp" type="number" min="0" step="0.01" dir="ltr" required>
                    <div v-if="open.errors.opening_float" class="err">{{ open.errors.opening_float }}</div><div v-if="open.errors.shift" class="err">{{ open.errors.shift }}</div></div>
                <div class="fld" style="align-self:end"><button class="btn green" type="submit" :disabled="open.processing || open.opening_float === ''"><Icon name="check" size="sm" />{{ t('cs_open_btn') }}</button></div>
            </form>
        </Card>
        <Card :title="t('cs_previous')" acc="amber" pad0>
            <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('cs_shift') }}</th><th class="num">{{ t('cs_variance') }}</th></tr></thead>
                <tbody>
                    <tr v-for="s in previous" :key="s.id"><td><span dir="ltr">{{ s.number }}</span><div class="xs mute">{{ s.cashier }}</div></td>
                        <td class="num" dir="ltr"><span :class="s.variance < 0 ? 'neg' : s.variance > 0 ? 'pos' : 'mute'">{{ s.variance > 0 ? '+' : '' }}{{ money(s.variance) }}</span><div v-if="s.explained" class="xs mute">{{ t('cs_explained', { n: money(s.explained) }) }}</div></td></tr>
                    <tr v-if="!previous.length"><td colspan="2" class="mute" style="text-align:center;padding:20px">{{ t('cs_no_previous') }}</td></tr>
                </tbody></table></div>
        </Card>
    </div>

    <div v-else class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <div class="tiles">
                <Tile :label="t('cs_t_cash')" :value="`${money(shift.totals.by_method.cash)}`" icon="cash" color="green" />
                <Tile :label="t('cs_t_card')" :value="money(shift.totals.by_method.card)" icon="card" color="blue" />
                <Tile :label="t('cs_t_wallet')" :value="money(shift.totals.by_method.wallet + shift.totals.by_method.transfer)" icon="phone" color="teal" />
                <Tile :label="t('cs_t_expected')" :value="money(shift.totals.expected)" icon="wallet" color="violet" :note="t('cs_t_float', { n: money(shift.opening_float) })" />
            </div>

            <Card :title="t('cs_payments')" acc="blue" pad0>
                <div class="tw"><table class="tbl">
                    <thead><tr><th>{{ t('cs_col_time') }}</th><th>{{ t('cs_col_receipt') }}</th><th>{{ t('cs_col_patient') }}</th><th>{{ t('cs_col_method') }}</th><th class="num">{{ t('cs_col_amount') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="p in payments" :key="p.id" :class="{ 'is-off': p.status === 'voided' }">
                            <td dir="ltr">{{ p.time }}</td>
                            <td><Link :href="`/payments/${p.id}`" class="b" dir="ltr">{{ p.number }}</Link> <span class="xs mute">{{ t('py_t_' + p.type) }}</span><span v-if="p.status === 'voided'" class="bd bad nodot" style="margin-inline-start:6px">{{ t('py_voided') }}</span></td>
                            <td>{{ pn(p.patient) }}</td>
                            <td><span class="bd nodot" :class="badge(p.method)">{{ t('py_m_' + p.method) }}</span></td>
                            <td class="num" dir="ltr"><b :class="{ neg: p.type === 'refund' }">{{ p.type === 'refund' ? '−' : '' }}{{ money(p.amount) }}</b></td>
                        </tr>
                        <tr v-if="!payments.length"><td colspan="5" class="mute" style="text-align:center;padding:24px">{{ t('cs_none') }}</td></tr>
                    </tbody>
                </table></div>
            </Card>
        </div>

        <div class="col" style="gap:16px">
            <Card :title="t('cs_current')" acc="green">
                <dl class="kv">
                    <dt>{{ t('cs_shift') }}</dt><dd dir="ltr">{{ shift.number }}</dd>
                    <dt>{{ t('cs_cashier') }}</dt><dd>{{ shift.cashier }}</dd>
                    <dt>{{ t('cs_opened') }}</dt><dd dir="ltr">{{ shift.opened_at }}</dd>
                    <dt>{{ t('cs_float') }}</dt><dd dir="ltr">{{ money(shift.opening_float) }} {{ currency }}</dd>
                    <template v-if="shift.totals.expenses"><dt>{{ t('cs_expenses') }}</dt><dd dir="ltr">{{ money(shift.totals.expenses) }} {{ currency }}</dd></template>
                    <template v-if="shift.totals.moved"><dt>{{ t('cs_moved') }}</dt><dd dir="ltr">{{ money(shift.totals.moved) }} {{ currency }}</dd></template>
                    <template v-if="shift.branch"><dt>{{ t('cs_branch') }}</dt><dd>{{ nm(shift.branch) }}</dd></template>
                    <dt>{{ t('cs_status') }}</dt><dd><span class="bd ok">{{ t('cs_status_open') }}</span></dd>
                </dl>
            </Card>
            <Card :title="t('cs_previous')" acc="amber" pad0>
                <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('cs_shift') }}</th><th class="num">{{ t('cs_variance') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="s in previous" :key="s.id"><td><span dir="ltr">{{ s.number }}</span></td>
                            <td class="num" dir="ltr"><span :class="s.variance < 0 ? 'neg' : s.variance > 0 ? 'pos' : 'mute'">{{ s.variance > 0 ? '+' : '' }}{{ money(s.variance) }}</span><div v-if="s.explained" class="xs mute">{{ t('cs_explained', { n: money(s.explained) }) }}</div></td></tr>
                        <tr v-if="!previous.length"><td colspan="2" class="mute" style="text-align:center;padding:20px">{{ t('cs_no_previous') }}</td></tr>
                    </tbody></table></div>
            </Card>
        </div>
    </div>

    <Card v-if="others.length" :title="t('cs_others')" acc="violet" class="mt">
        <div v-for="o in others" :key="o.id" class="row listrow">
            <div><b dir="ltr">{{ o.number }}</b><div class="xs mute">{{ o.cashier }} · {{ o.opened_at }}</div></div><span class="sp"></span>
            <span class="small mute" dir="ltr">{{ money(o.totals.expected) }} {{ currency }}</span>
            <button type="button" class="btn line sm" @click="startClose(o)">{{ t('cs_close') }}</button>
        </div>
    </Card>

    <Modal v-if="closing" @close="closing = null">
        <form class="mdl w" @submit.prevent="doClose" novalidate>
            <div class="mh"><h3>{{ t('cs_close_title') }} — <span dir="ltr">{{ closing.number }}</span></h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="closing = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="grid g2">
                    <div>
                        <div class="b mb">{{ t('cs_count') }}</div>
                        <div v-for="d in denominations" :key="d" class="row mt2" style="gap:8px"><span class="kbd" style="min-width:60px;text-align:center" dir="ltr">{{ d }}</span>×<input v-model="counts[d]" class="inp sm" :aria-label="`${t('cs_count')}: ${d}`" type="number" min="0" dir="ltr" style="width:100px"></div>
                        <div class="fld mt"><label>{{ t('cs_count_total') }}</label><input v-model="total" class="inp sm" type="number" min="0" step="0.01" dir="ltr"></div>
                    </div>
                    <div>
                        <dl class="kv">
                            <template v-if="closing.totals.expenses"><dt>{{ t('cs_expenses') }}</dt><dd dir="ltr">{{ money(closing.totals.expenses) }} {{ currency }}</dd></template>
                            <template v-if="closing.totals.moved"><dt>{{ t('cs_moved') }}</dt><dd dir="ltr">{{ money(closing.totals.moved) }} {{ currency }}</dd></template>
                            <dt>{{ t('cs_expected') }}</dt><dd dir="ltr">{{ money(expected) }} {{ currency }}</dd>
                            <dt>{{ t('cs_counted') }}</dt><dd dir="ltr">{{ money(counted) }} {{ currency }}</dd>
                            <dt>{{ t('cs_variance') }}</dt><dd dir="ltr"><b :class="variance < 0 ? 'neg' : variance > 0 ? 'pos' : ''">{{ variance > 0 ? '+' : '' }}{{ money(variance) }}</b></dd>
                        </dl>
                        <div v-if="variance !== 0" class="note" style="margin-top:12px"><Icon name="alert" size="sm" /><span>{{ t('cs_variance_note', { n: money(Math.abs(variance)) }) }}</span></div>
                        <div v-else-if="counted > 0" class="note ok" style="margin-top:12px"><Icon name="check" size="sm" /><span>{{ t('cs_no_variance') }}</span></div>
                        <div class="fld mt"><label>{{ t('inv_notes') }}</label><input v-model="notes" class="inp sm"></div>
                        <div v-for="(m, k) in errors" :key="k" class="err">{{ m }}</div>
                    </div>
                </div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="closing = null">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="busy">{{ t('cs_confirm_close') }}</button></div>
        </form>
    </Modal>
</template>
