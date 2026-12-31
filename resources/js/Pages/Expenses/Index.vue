<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { drawerChoices, expenseTotals } from '@/lib/payables';

const props = defineProps({
    expenses: Object, filters: Object, categories: Array, accounts: Array, branch_list: Array, branch: Number, currency: String, today: String, vat: Object,
    balances: Object, all_branches: Boolean, month_total: Number, drawers: Array, can_manage_categories: Boolean,
});
const { t, nm } = useT();

// ── the list ──
const f = reactive({ q: props.filters.q, status: props.filters.status, category: props.filters.category, from: props.filters.from, to: props.filters.to });
let timer;
const refresh = () => router.get('/expenses', { q: f.q || undefined, status: f.status || undefined, category: f.category || undefined, from: f.from || undefined, to: f.to || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (s) => { f.status = s; refresh(); };

// ── a new expense ──
const open = ref(false);
const form = useForm({ expense_date: props.today, category_id: '', description: '', net: '', vat: false, paid_from: 'cash', drawer: '', branch_id: props.all_branches ? '' : props.branch, cash_branch_id: props.branch, receipt: null });
const cashOfWhich = computed(() => props.branch_list.length > 1 && form.branch_id === '' && form.paid_from === 'cash');     // a cost of the whole clinic, but cash leaves one branch
const totals = computed(() => expenseTotals(form.net, { vatOn: form.vat, vatRate: props.vat.rate }));
// where the cash came from: asked when a drawer could have paid it, and when the server says one could
const drawers = computed(() => (form.paid_from === 'cash' ? drawerChoices(props.drawers, form.branch_id || form.cash_branch_id, totals.value.total) : []));
const asksDrawer = computed(() => form.paid_from === 'cash' && (drawers.value.length > 0 || !!form.errors.drawer));
const over = computed(() => { const d = drawers.value.find((x) => x.id === form.drawer); return d && !d.open && totals.value.total > d.left ? d : null; });
watch([drawers, asksDrawer], () => { if (!asksDrawer.value || (form.drawer !== 'safe' && !drawers.value.some((d) => d.id === form.drawer))) form.drawer = ''; });
const onFile = (e) => { form.receipt = e.target.files?.[0] ?? null; };
const save = () => form.post('/expenses', { forceFormData: true, preserveScroll: true, onSuccess: () => { open.value = false; form.reset('category_id', 'description', 'net', 'vat', 'drawer', 'receipt'); } });

// ── voiding ──
const picked = ref(null);                      // the list is sent again after a refusal: show the row as it is now, or as it was when it left the list
const voiding = computed(() => picked.value && (props.expenses.data.find((e) => e.id === picked.value.id) ?? picked.value));
const reason = ref('');
const cash = ref('');                          // when the shift that paid is closed: what happened to the money
const startVoid = (e) => { picked.value = e; reason.value = ''; cash.value = ''; };
const doVoid = () => { if (reason.value.trim()) router.post(`/expenses/${voiding.value.id}/void`, { reason: reason.value, ...(cash.value ? { money: cash.value } : {}) }, { preserveScroll: true, onSuccess: () => { picked.value = null; reason.value = ''; } }); };

// ── a new category ──
const catOpen = ref(false);
const cat = useForm({ name: '', name_ar: '', account_code: '' });
const saveCat = () => cat.post('/expense-categories', { preserveScroll: true, onSuccess: () => { catOpen.value = false; cat.reset(); } });
</script>

<template>
    <Head :title="t('px_exp_title')" />
    <PageHeader :title="t('px_exp_title')" :subtitle="t('px_exp_sub')">
        <ExportButtons list="expenses" />
        <button v-if="can_manage_categories" type="button" class="btn line" data-test="px-cat-open" @click="catOpen = true"><Icon name="plus" size="sm" />{{ t('px_cat_new') }}</button>
        <button type="button" class="btn" data-test="px-new" @click="open = true"><Icon name="plus" size="sm" />{{ t('px_exp_new') }}</button>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('px_exp_month')" :value="`${money(month_total)} ${currency}`" icon="receipt" color="amber" />
        <Tile :label="t(all_branches ? 'mv_cash_all' : 'px_cash_here')" :value="`${money(balances.cash)} ${currency}`" icon="cash" color="green" />
        <Tile :label="t('px_bank')" :value="`${money(balances.bank)} ${currency}`" icon="card" color="blue" />
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('px_search')" :aria-label="t('px_search')" @input="typing"></div>
        <select v-model="f.category" class="inp" :aria-label="t('px_f_category')" @change="refresh"><option value="">{{ t('px_all') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ nm(c) }}</option></select>
        <div class="chips"><button v-for="s in ['', 'posted', 'voided']" :key="s" type="button" class="chip" :class="{ on: f.status === s }" @click="pick(s)">{{ s ? t('px_' + s) : t('px_all') }}</button></div>
    </div>

    <div class="tw"><table class="tbl">
        <thead><tr><th>{{ t('px_col_no') }}</th><th>{{ t('px_col_what') }}</th><th>{{ t('px_col_category') }}</th><th>{{ t('px_col_paid_from') }}</th><th class="num">{{ t('px_col_total') }}</th><th>{{ t('px_col_status') }}</th><th></th></tr></thead>
        <tbody>
            <tr v-for="e in expenses.data" :key="e.id" data-test="px-expense">
                <td><b dir="ltr">{{ e.number }}</b><div class="xs mute" dir="ltr">{{ e.date }}</div></td>
                <td>{{ e.description }}<div v-if="e.shared" class="xs mute" data-test="px-shared">{{ t('fa_shared') }}</div><div v-if="e.void_reason" class="xs mute">{{ e.void_reason }}</div></td>
                <td>{{ nm(e.category) }}</td>
                <td>{{ t('px_from_' + e.paid_from) }}<div v-if="e.shift" class="xs mute"><span dir="ltr">{{ e.shift }}</span></div></td>
                <td class="num" dir="ltr"><b>{{ money(e.total) }}</b><div v-if="e.vat" class="xs mute">{{ t('px_sum_vat') }} {{ money(e.vat) }}</div></td>
                <td><span class="bd" :class="e.status === 'posted' ? 'ok' : 'mute'">{{ t('px_' + e.status) }}</span></td>
                <td style="text-align:end">
                    <a v-if="e.has_receipt" :href="`/expenses/${e.id}/receipt`" class="btn line sm">{{ t('px_receipt') }}</a>
                    <button v-if="e.status === 'posted'" type="button" class="btn line sm" data-test="px-void" @click="startVoid(e)">{{ t('px_void') }}</button>
                </td>
            </tr>
            <tr v-if="!expenses.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('px_none') }}</td></tr>
        </tbody>
    </table><Pager :data="expenses" /></div>

    <Modal v-if="open" class="no-print" @close="open = false">
        <form class="mdl" novalidate @submit.prevent="save">
            <div class="mh"><h3>{{ t('px_exp_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('px_f_date') }}</label><input v-model="form.expense_date" class="inp" type="date" dir="ltr" :max="today" data-test="px-date"><div v-if="form.errors.expense_date" class="err">{{ form.errors.expense_date }}</div></div>
                <div class="fld"><label>{{ t('px_f_category') }}</label><select v-model="form.category_id" class="inp" data-test="px-category"><option value="" disabled>{{ t('lx_pick_supplier') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ nm(c) }}</option></select><div v-if="form.errors.category_id" class="err">{{ form.errors.category_id }}</div></div>
                <div class="fld full"><label>{{ t('px_f_what') }}</label><input v-model="form.description" class="inp" data-test="px-what"><div v-if="form.errors.description" class="err">{{ form.errors.description }}</div></div>
                <div class="fld"><label>{{ t('px_f_amount') }} ({{ currency }})</label><input v-model="form.net" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="px-net"><div v-if="form.errors.net" class="err">{{ form.errors.net }}</div></div>
                <div class="fld"><label>{{ t('px_col_paid_from') }}</label>
                    <div class="chips"><button v-for="k in ['cash', 'bank']" :key="k" type="button" class="chip" :class="{ on: form.paid_from === k }" :data-test="'px-from-' + k" @click="form.paid_from = k">{{ t('px_from_' + k) }}</button></div><FieldError of="paid_from" /></div>
                <div v-if="vat.on" class="fld full setup-row"><div style="flex:1">{{ t('px_f_vat', { rate: vat.rate }) }}</div>
                    <button type="button" class="sw" :class="{ on: form.vat }" role="switch" :aria-checked="form.vat" :aria-label="t('px_f_vat', { rate: vat.rate })" data-test="px-vat" @click="form.vat = !form.vat"></button></div>
                <div v-if="branch_list.length > 1" class="fld"><label>{{ t('px_f_branch') }}</label><select v-model="form.branch_id" class="inp" data-test="px-branch"><option value="">{{ t('fa_shared') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                <div v-if="cashOfWhich" class="fld"><label>{{ t('px_f_cash_branch') }}</label><select v-model="form.cash_branch_id" class="inp" data-test="px-cash-branch"><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="cash_branch_id" /></div>
                <div v-if="asksDrawer" class="fld full"><label for="px-drawer">{{ t('px_f_drawer') }}</label>
                    <select id="px-drawer" v-model="form.drawer" class="inp" data-test="px-drawer">
                        <option value="" disabled>{{ t('px_drawer_pick') }}</option>
                        <option value="safe">{{ t('px_drawer_safe') }}</option>
                        <option v-for="d in drawers" :key="d.id" :value="d.id">{{ t(d.open ? 'px_drawer_open' : 'px_drawer_closed', { name: d.cashier, number: d.number, left: money(d.left) }) }}</option>
                    </select>
                    <div v-if="over" class="small mute" data-test="px-drawer-over">{{ t('px_drawer_over', { short: money(over.left), over: money(totals.total - over.left) }) }}</div>
                    <div v-if="form.errors.drawer" class="err">{{ form.errors.drawer }}</div></div>
                <div class="fld full"><label>{{ t('px_f_receipt') }}</label><input class="inp" type="file" accept="image/*,application/pdf" @change="onFile"><div v-if="form.errors.receipt" class="err">{{ form.errors.receipt }}</div></div>
            </div>
            <div class="row mt"><b>{{ t('px_total_paid') }}</b><span class="sp"></span><b dir="ltr" data-test="px-total">{{ money(totals.total) }} {{ currency }}</b></div>
            <div v-if="form.errors.amount" class="err" data-test="px-error">{{ form.errors.amount }}</div></div>
            <div class="mf"><button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="form.processing || !form.category_id || !(totals.net > 0) || !form.description.trim() || (asksDrawer && !form.drawer)" data-test="px-save">{{ t('save') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="voiding" class="no-print" @close="picked = null">
        <form class="mdl" novalidate @submit.prevent="doVoid">
            <div class="mh"><h3>{{ t('px_void_title', { number: voiding.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="picked = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div v-if="voiding.drawer_closed" class="fld mb"><label>{{ t('px_void_money') }}</label>
                    <div class="chips"><button v-for="k in ['mistake', 'returned']" :key="k" type="button" class="chip" :class="{ on: cash === k }" :aria-pressed="cash === k" :data-test="'px-money-' + k" @click="cash = k">{{ t('px_void_' + k) }}</button></div>
                    <div v-if="cash" class="small mute">{{ t(`px_void_${cash}_note`, { n: `${money(voiding.total)} ${currency}` }) }}</div><FieldError of="money" /></div>
                <p v-else class="mute mb">{{ t('px_void_text') }}</p>
                <div class="fld"><label>{{ t('px_void_reason') }}</label><input v-model="reason" class="inp" required data-test="px-reason"><FieldError of="reason" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="picked = null">{{ t('back') }}</button><button class="btn red" type="submit" :disabled="!reason.trim() || (voiding.drawer_closed && !cash)" data-test="px-void-confirm">{{ t('px_void_expense') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="catOpen" class="no-print" @close="catOpen = false">
        <form class="mdl" novalidate @submit.prevent="saveCat">
            <div class="mh"><h3>{{ t('px_cat_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="catOpen = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld"><label>{{ t('px_cat_name') }}</label><input v-model="cat.name" class="inp" data-test="px-cat-name"><div v-if="cat.errors.name" class="err">{{ cat.errors.name }}</div></div>
                <div class="fld"><label>{{ t('px_cat_name_ar') }}</label><input v-model="cat.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                <div class="fld full"><label>{{ t('px_cat_account') }}</label><select v-model="cat.account_code" class="inp" data-test="px-cat-account"><option value="" disabled>{{ t('px_pick_account') }}</option><option v-for="a in accounts" :key="a.code" :value="a.code">{{ a.code }} · {{ nm(a) }}</option></select><FieldError of="account_code" /></div>
            </div></div>
            <div class="mf"><button class="btn line" type="button" @click="catOpen = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="cat.processing || !cat.name.trim() || !cat.account_code" data-test="px-cat-save">{{ t('save') }}</button></div>
        </form>
    </Modal>
</template>
