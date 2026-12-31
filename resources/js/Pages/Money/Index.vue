<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import ExportButtons from '@/Components/ExportButtons.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { drawerChoices } from '@/lib/payables';

const props = defineProps({
    movements: Object, filters: Object, kinds: Array, branch_list: Array, branch: Number, all_branches: Boolean, drawers: Array, safes: Object, balances: Object, owed: Object,
    currency: String, today: String,
});
const { t, nm } = useT();

// ── the list ──
const f = reactive({ ...props.filters });
let timer;
const refresh = () => router.get('/money', Object.fromEntries(['q', 'kind', 'status', 'from', 'to'].map((k) => [k, f[k] || undefined])), { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pickStatus = (s) => { f.status = s; refresh(); };

// ── a new movement ──
const empty = () => ({ kind: '', amount: '', moved_on: props.today, place: '', drawer: '', branch_id: props.branch, reference: '', note: '' });
const open = ref(false);
const form = useForm(empty()).transform((d) => ({ ...d, drawer: String(d.drawer) }));     // the id of a shift, or "safe"
const start = () => { form.clearErrors(); Object.assign(form, empty()); open.value = true; };
const owedFor = (k) => Number(props.owed?.[k]) || 0;
const pickKind = (k) => {
    if (owedFor(k) || owedFor(form.kind)) form.amount = owedFor(k) ? String(owedFor(k)) : '';     // what is owed is offered, and can be made smaller
    form.kind = k;
    form.place = { to_bank: 'cash', to_cash: 'bank' }[k] ?? '';
};
const transfer = computed(() => ['to_bank', 'to_cash'].includes(form.kind));
const cashOut = computed(() => form.place === 'cash' && form.kind !== 'owner_in');
const cashIn = computed(() => form.kind === 'to_cash' || (form.kind === 'owner_in' && form.place === 'cash'));
// where the cash came from: asked when a drawer could have paid it, and when the server says one could
const drawers = computed(() => (cashOut.value ? drawerChoices(props.drawers, form.branch_id, Number(form.amount) || 0) : []));
const asksDrawer = computed(() => cashOut.value && (drawers.value.length > 0 || !!form.errors.drawer));
const safe = computed(() => Number(props.safes?.[form.branch_id]) || 0);
const safeLess = computed(() => form.drawer === 'safe' && Number(form.amount) > safe.value);
watch([drawers, asksDrawer], () => { if (!asksDrawer.value || (form.drawer !== 'safe' && !drawers.value.some((d) => d.id === form.drawer))) form.drawer = ''; });
const save = () => form.post('/money', { preserveScroll: true, onSuccess: () => { open.value = false; } });

// ── voiding ──
const picked = ref(null);                      // the list is sent again after a refusal: show the row as it is now, or as it was when it left the list
const voiding = computed(() => picked.value && (props.movements.data.find((m) => m.id === picked.value.id) ?? picked.value));
const reason = ref('');
const cash = ref('');                          // when the shift it was taken from is closed: what happened to the money
const startVoid = (m) => { picked.value = m; reason.value = ''; cash.value = ''; };
const doVoid = () => { if (reason.value.trim()) router.post(`/money/${voiding.value.id}/void`, { reason: reason.value, ...(cash.value ? { money: cash.value } : {}) }, { preserveScroll: true, onSuccess: () => { picked.value = null; reason.value = ''; } }); };
</script>

<template>
    <Head :title="t('mv_title')" />
    <PageHeader :title="t('mv_title')" :subtitle="t('mv_sub')">
        <ExportButtons list="movements" />
        <button type="button" class="btn" data-test="mv-new" @click="start"><Icon name="plus" size="sm" />{{ t('mv_new') }}</button>
    </PageHeader>

    <div class="tiles wide">
        <Tile :label="t(all_branches ? 'mv_cash_all' : 'px_cash_here')" :value="money(balances.cash)" :note="currency" icon="cash" color="green" />
        <Tile :label="t('px_bank')" :value="money(balances.bank)" :note="currency" icon="card" color="blue" />
        <Tile v-for="(v, k) in owed" :key="k" :label="t('mv_owed_' + k)" :value="money(v)" :note="currency" icon="receipt" color="amber" />
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('mv_search')" :aria-label="t('mv_search')" data-test="mv-q" @input="typing"></div>
        <select v-model="f.kind" class="inp" :aria-label="t('mv_f_kind')" data-test="mv-f-kind" @change="refresh"><option value="">{{ t('px_all') }}</option><option v-for="k in kinds" :key="k" :value="k">{{ t('mv_k_' + k) }}</option></select>
        <input v-model="f.from" class="inp" type="date" dir="ltr" :aria-label="t('mv_from')" :title="t('mv_from')" data-test="mv-f-from" @change="refresh">
        <input v-model="f.to" class="inp" type="date" dir="ltr" :aria-label="t('mv_to')" :title="t('mv_to')" data-test="mv-f-to" @change="refresh">
        <div class="chips"><button v-for="s in ['', 'posted', 'voided']" :key="s" type="button" class="chip" :class="{ on: f.status === s }" @click="pickStatus(s)">{{ s ? t('px_' + s) : t('px_all') }}</button></div>
    </div>

    <div class="tw"><table class="tbl">
        <thead><tr><th>{{ t('px_col_no') }}</th><th>{{ t('mv_f_kind') }}</th><th class="num">{{ t('au_col_amount') }}</th><th>{{ t('mv_f_place') }}</th><th v-if="branch_list.length > 1">{{ t('px_f_branch') }}</th><th>{{ t('mv_col_by') }}</th><th>{{ t('px_col_status') }}</th><th></th></tr></thead>
        <tbody>
            <tr v-for="m in movements.data" :key="m.id" data-test="mv-row">
                <td><b dir="ltr">{{ m.number }}</b><div class="xs mute"><span dir="ltr">{{ m.date }}</span></div></td>
                <td>{{ t('mv_k_' + m.kind) }}<div v-if="m.reference" class="xs mute"><bdi>{{ m.reference }}</bdi></div><div v-if="m.note" class="xs mute">{{ m.note }}</div><div v-if="m.void_reason" class="xs mute">{{ m.void_reason }}</div></td>
                <td class="num" dir="ltr"><b>{{ money(m.amount) }}</b></td>
                <td>{{ t('px_from_' + m.place) }}<div v-if="m.shift" class="xs mute"><span dir="ltr">{{ m.shift }}</span></div></td>
                <td v-if="branch_list.length > 1">{{ nm(m.branch) }}</td>
                <td>{{ m.by }}</td>
                <td><span class="bd" :class="m.status === 'posted' ? 'ok' : 'mute'">{{ t('px_' + m.status) }}</span></td>
                <td style="text-align:end"><button v-if="m.status === 'posted'" type="button" class="btn line sm" data-test="mv-void" @click="startVoid(m)">{{ t('px_void') }}</button></td>
            </tr>
            <tr v-if="!movements.data.length"><td :colspan="branch_list.length > 1 ? 8 : 7" class="mute" style="text-align:center;padding:32px">{{ t('px_none') }}</td></tr>
        </tbody>
    </table><Pager :data="movements" /></div>

    <Modal v-if="open" class="no-print" @close="open = false">
        <form class="mdl" novalidate @submit.prevent="save">
            <div class="mh"><h3>{{ t('mv_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld full"><label>{{ t('mv_f_kind') }}</label>
                    <div class="chips"><button v-for="k in kinds" :key="k" type="button" class="chip" :class="{ on: form.kind === k }" :aria-pressed="form.kind === k" :data-test="'mv-kind-' + k" @click="pickKind(k)">{{ t('mv_k_' + k) }}</button></div><FieldError of="kind" /></div>
                <div class="fld"><label for="mv-amount">{{ t('au_col_amount') }} ({{ currency }})</label><input id="mv-amount" v-model="form.amount" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="mv-amount"><FieldError of="amount" /></div>
                <div class="fld"><label for="mv-date">{{ t('px_f_date') }}</label><input id="mv-date" v-model="form.moved_on" class="inp" type="date" dir="ltr" :max="today" data-test="mv-date"><FieldError of="moved_on" /></div>
                <div v-if="form.kind && !transfer" class="fld"><label>{{ t('mv_f_place') }}</label>
                    <div class="chips"><button v-for="k in ['cash', 'bank']" :key="k" type="button" class="chip" :class="{ on: form.place === k }" :aria-pressed="form.place === k" :data-test="'mv-place-' + k" @click="form.place = k">{{ t('px_from_' + k) }}</button></div><FieldError of="place" /></div>
                <div v-if="branch_list.length > 1" class="fld"><label for="mv-branch">{{ t('px_f_branch') }}</label><select id="mv-branch" v-model="form.branch_id" class="inp" data-test="mv-branch"><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                <div v-if="asksDrawer" class="fld full"><label for="mv-drawer">{{ t('px_f_drawer') }}</label>
                    <select id="mv-drawer" v-model="form.drawer" class="inp" data-test="mv-drawer">
                        <option value="" disabled>{{ t('px_drawer_pick') }}</option>
                        <option value="safe">{{ t('mv_safe', { left: money(safe) }) }}</option>
                        <option v-for="d in drawers" :key="d.id" :value="d.id">{{ t(d.open ? 'px_drawer_open' : 'px_drawer_closed', { name: d.cashier, number: d.number, left: money(d.left) }) }}</option>
                    </select>
                    <div v-if="safeLess" class="small mute" data-test="mv-safe-less">{{ t('mv_safe_less', { left: money(safe) }) }}</div>
                    <FieldError of="drawer" /></div>
                <p v-if="cashIn" class="small mute full" data-test="mv-to-safe">{{ t('mv_to_safe') }}</p>
                <div class="fld"><label for="mv-ref">{{ t('tx_f_ref') }}</label><input id="mv-ref" v-model="form.reference" class="inp" maxlength="100" data-test="mv-ref"><FieldError of="reference" /></div>
                <div class="fld"><label for="mv-note">{{ t('mv_f_note') }}</label><input id="mv-note" v-model="form.note" class="inp" maxlength="255" data-test="mv-note"><FieldError of="note" /></div>
            </div></div>
            <div class="mf"><button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="form.processing || !form.kind || !form.place || !(Number(form.amount) > 0) || !form.moved_on || (asksDrawer && !form.drawer)" data-test="mv-save">{{ t('save') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="voiding" class="no-print" @close="picked = null">
        <form class="mdl" novalidate @submit.prevent="doVoid">
            <div class="mh"><h3>{{ t('px_void_title', { number: voiding.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="picked = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div v-if="voiding.drawer_closed" class="fld mb"><label>{{ t('px_void_money') }}</label>
                    <div class="chips"><button v-for="k in ['mistake', 'returned']" :key="k" type="button" class="chip" :class="{ on: cash === k }" :aria-pressed="cash === k" :data-test="'mv-money-' + k" @click="cash = k">{{ t('px_void_' + k) }}</button></div>
                    <div v-if="cash" class="small mute">{{ t(`px_void_${cash}_note`, { n: `${money(voiding.amount)} ${currency}` }) }}</div><FieldError of="money" /></div>
                <p v-else class="mute mb">{{ t('mv_void_text') }}</p>
                <div class="fld"><label for="mv-reason">{{ t('px_void_reason') }}</label><input id="mv-reason" v-model="reason" class="inp" required data-test="mv-reason"><FieldError of="reason" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="picked = null">{{ t('back') }}</button><button class="btn red" type="submit" :disabled="!reason.trim() || (voiding.drawer_closed && !cash)" data-test="mv-void-confirm">{{ t('mv_void_confirm') }}</button></div>
        </form>
    </Modal>
</template>
