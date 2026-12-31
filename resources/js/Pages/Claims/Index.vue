<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money, compact } from '@/lib/format';

const props = defineProps({ claims: Object, filters: Object, tab: String, counts: Object, tiles: Object, insurers: Array, aging: Object, currency: String, can_money: Boolean });
const { t, nm, pn } = useT();

const badge = (s) => ({ draft: 'mute', submitted: 'info', pending: 'warn', approved: 'teal', rejected: 'bad', settled: 'ok', cancelled: 'mute' }[s] ?? 'mute');
const STATUSES = ['all', 'draft', 'submitted', 'pending', 'approved', 'rejected', 'settled', 'cancelled'];

const f = reactive({ q: props.filters.q, status: props.filters.status });
let timer;
const go = (extra = {}) => router.get('/claims', { q: f.q || undefined, status: f.status || undefined, tab: props.tab === 'aging' ? 'aging' : undefined, ...extra }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(() => go(), 300); };
const pick = (k) => { f.status = k === 'all' ? '' : k; go(); };
const on = (k) => (k === 'all' ? !f.status : f.status === k);
const tabTo = (k) => router.get('/claims', k === 'aging' ? { tab: 'aging' } : {}, { preserveScroll: true, preserveState: false });

// ── create a batch: the insurer, then the invoices waiting to be claimed ──
const open = ref(false);
const form = reactive({ insurer_id: '', reference: '', notes: '' });
const waiting = ref([]);
const chosen = reactive({});
const loading = ref(false);
const errors = ref({});
const startNew = () => { form.insurer_id = ''; form.reference = ''; form.notes = ''; waiting.value = []; Object.keys(chosen).forEach((k) => delete chosen[k]); errors.value = {}; open.value = true; };
watch(() => form.insurer_id, async (id) => {
    waiting.value = []; Object.keys(chosen).forEach((k) => delete chosen[k]);
    if (!id) return;
    loading.value = true;
    try { const { data } = await window.axios.get('/claims/claimable', { params: { insurer_id: id } }); waiting.value = data.invoices; } finally { loading.value = false; }
});
const ids = computed(() => waiting.value.filter((i) => chosen[i.id]).map((i) => i.id));
const amount = computed(() => waiting.value.filter((i) => chosen[i.id]).reduce((s, i) => s + i.due, 0));
const all = computed({ get: () => waiting.value.length > 0 && ids.value.length === waiting.value.length, set: (v) => waiting.value.forEach((i) => (chosen[i.id] = v)) });
const create = () => router.post('/claims', { insurer_id: form.insurer_id, invoice_ids: ids.value, reference: form.reference || null, notes: form.notes || null }, { onError: (e) => (errors.value = e) });
</script>

<template>
    <Head :title="t('cl_title')" />
    <PageHeader :title="t('cl_title')" :subtitle="t('cl_sub')">
        <button type="button" class="btn" @click="startNew"><Icon name="plus" size="sm" />{{ t('cl_new') }}</button>
    </PageHeader>

    <div class="tabs" role="tablist">
        <button type="button" role="tab" :class="{ on: tab === 'claims' }" :aria-selected="tab === 'claims'" @click="tabTo('claims')">{{ t('cl_tab_claims') }}</button>
        <button type="button" role="tab" :class="{ on: tab === 'aging' }" :aria-selected="tab === 'aging'" @click="tabTo('aging')">{{ t('cl_tab_aging') }}</button>
    </div>

    <template v-if="tab === 'claims'">
        <div class="tiles">
            <Tile :label="t('cl_t_sent')" :value="`${compact(tiles.sent)} ${currency}`" icon="clock" color="amber" />
            <Tile :label="t('cl_t_approved')" :value="`${compact(tiles.approved)} ${currency}`" icon="check" color="teal" />
            <Tile :label="t('cl_t_rejected')" :value="`${compact(tiles.rejected)} ${currency}`" icon="x" color="red" :note="t('cl_t_rejected_note', { n: tiles.rejected_count })" />
            <Tile :label="t('cl_t_collected')" :value="`${compact(tiles.collected)} ${currency}`" icon="cash" color="green" :note="tiles.avg_days === null ? '' : t('cl_t_avg', { n: tiles.avg_days })" />
        </div>

        <div class="toolbar">
            <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('cl_search')" :aria-label="t('cl_search')" @input="typing"></div>
            <div class="chips"><button v-for="k in STATUSES" :key="k" type="button" class="chip" :class="{ on: on(k) }" @click="pick(k)">{{ t('cl_f_' + k) }} <span class="n">{{ counts[k] }}</span></button></div>
        </div>

        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('cl_col_claim') }}</th><th>{{ t('cl_col_insurer') }}</th><th class="num">{{ t('cl_col_invoices') }}</th><th class="num">{{ t('cl_col_amount') }}</th><th>{{ t('cl_col_status') }}</th><th>{{ t('cl_col_note') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="c in claims.data" :key="c.id" class="rowlink" @click="router.visit(`/claims/${c.id}`)">
                        <td><Link :href="`/claims/${c.id}`" class="b" dir="ltr" @click.stop>{{ c.number }}</Link><div class="xs mute" dir="ltr">{{ c.date }}</div></td>
                        <td>{{ nm(c.insurer) }}</td>
                        <td class="num">{{ c.invoices }}</td>
                        <td class="num" dir="ltr"><b>{{ money(c.claimed) }}</b></td>
                        <td><span class="bd" :class="badge(c.status)">{{ t('cl_status_' + c.status) }}</span></td>
                        <td><span v-if="c.note" class="neg small">{{ c.note }}</span><span v-else class="faint">—</span></td>
                        <td class="num" @click.stop>
                            <Link v-if="c.status === 'rejected'" :href="`/claims/${c.id}`" class="btn soft xs">{{ t('cl_fix') }}</Link>
                            <Link v-else-if="c.status === 'approved' && can_money" :href="`/claims/${c.id}`" class="btn soft xs">{{ t('cl_record_payment') }}</Link>
                        </td>
                    </tr>
                    <tr v-if="!claims.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('cl_none') }}</td></tr>
                </tbody>
            </table>
            <Pager :data="claims" />
        </div>
    </template>

    <template v-else-if="aging">
        <p class="small mute" style="margin-bottom:12px">{{ t('cl_aging_sub', { date: aging.as_of }) }}</p>
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('cl_col_insurer') }}</th><th v-for="b in aging.buckets" :key="b" class="num">{{ t('cl_age_' + b) }}</th><th class="num">{{ t('cl_aging_total') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in aging.rows" :key="r.insurer.id"><td>{{ nm(r.insurer) }}</td>
                        <td v-for="(b, k) in aging.buckets" :key="b" class="num" dir="ltr" :class="{ neg: k > 2 && r.buckets[b] > 0 }">{{ money(r.buckets[b]) }}</td><td class="num b" dir="ltr">{{ money(r.total) }}</td></tr>
                    <tr v-if="!aging.rows.length"><td :colspan="aging.buckets.length + 2" class="mute" style="text-align:center;padding:28px">{{ t('cl_aging_none') }}</td></tr>
                    <tr v-else class="tot"><td>{{ t('cl_aging_total') }}</td><td v-for="b in aging.buckets" :key="b" class="num" dir="ltr">{{ money(aging.totals[b]) }}</td><td class="num" dir="ltr">{{ money(aging.total) }}</td></tr>
                </tbody>
            </table>
        </div>
        <div v-if="aging.difference !== null" class="note mt" :class="Math.abs(aging.difference) < 0.01 ? 'ok' : 'warn'" role="status"><Icon :name="Math.abs(aging.difference) < 0.01 ? 'check' : 'alert'" size="sm" />
            <span v-if="Math.abs(aging.difference) < 0.01">{{ t('cl_aging_ledger', { ledger: `${money(aging.ledger)} ${currency}` }) }}</span>
            <span v-else>{{ t('cl_aging_diff', { n: money(Math.abs(aging.difference)) }) }}</span></div>
        <div v-if="aging.unclaimed > 0" class="small mute" style="margin-top:8px">{{ t('cl_aging_unclaimed', { n: `${money(aging.unclaimed)} ${currency}` }) }}</div>
    </template>

    <Modal v-if="open" @close="open = false">
        <form class="mdl w" @submit.prevent="create" novalidate>
            <div class="mh"><h3>{{ t('cl_new_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="form">
                    <div class="fld"><label>{{ t('cl_pick_insurer') }}</label>
                        <select v-model="form.insurer_id" class="inp"><option value="">—</option><option v-for="i in insurers" :key="i.id" :value="i.id">{{ nm(i) }} ({{ i.claimable }})</option></select><FieldError of="insurer_id" /></div>
                    <div class="fld"><label>{{ t('cl_reference') }}</label><input v-model="form.reference" class="inp" dir="ltr"><FieldError of="reference" /></div>
                </div>
                <div v-if="form.insurer_id && !loading && !waiting.length" class="note" style="margin-top:12px"><Icon name="info" size="sm" /><span>{{ t('cl_no_claimable') }}</span></div>
                <div v-if="waiting.length" class="tw mt"><table class="tbl dense">
                    <thead><tr><th style="width:36px"><input v-model="all" type="checkbox" :aria-label="t('cl_select_all')"></th><th>{{ t('cl_inv_col') }}</th><th>{{ t('inv_col_patient') }}</th><th class="num">{{ t('cl_due') }}</th></tr></thead>
                    <tbody><tr v-for="i in waiting" :key="i.id"><td><input v-model="chosen[i.id]" type="checkbox" :aria-label="i.number"></td><td><span dir="ltr">{{ i.number }}</span><div class="xs mute" dir="ltr">{{ i.date }}</div></td><td>{{ pn(i.patient) }}</td><td class="num" dir="ltr">{{ money(i.due) }}</td></tr></tbody>
                </table></div>
                <div v-if="waiting.length" class="row mt"><b>{{ t('cl_selected', { n: ids.length, amount: `${money(amount)} ${currency}` }) }}</b></div>
                <div v-if="errors.invoices || errors.invoice_ids" class="err" style="margin-top:8px">{{ errors.invoices || errors.invoice_ids }}</div>
                <div class="fld mt"><label>{{ t('cl_notes') }}</label><input v-model="form.notes" class="inp"><FieldError of="notes" /></div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!ids.length">{{ t('cl_create') }}</button></div>
        </form>
    </Modal>
</template>
