<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';
import { money, compact, today } from '@/lib/format';

const props = defineProps({ packages: Object, filters: Object, tab: String, counts: Object, tiles: Object, templates: Array, services: Array, doctors: Array, can_manage: Boolean, need_payment: Boolean, currency: String });
const { t, nm, pn } = useT();

const badge = (s) => ({ active: 'ok', partial: 'warn', completed: 'mute', expired: 'bad', cancelled: 'bad' }[s] ?? 'mute');
const FILTERS = ['all', 'active', 'partial', 'completed', 'expired', 'cancelled'];

const f = reactive({ q: props.filters.q, status: props.filters.status });
let timer;
const go = () => router.get('/packages', { q: f.q || undefined, status: f.status || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(go, 300); };
const pick = (k) => { f.status = k === 'all' ? '' : k; go(); };
const on = (k) => (k === 'all' ? !f.status : f.status === k);
const tabTo = (k) => router.get('/packages', k === 'catalog' ? { tab: 'catalog' } : {}, { preserveScroll: true, preserveState: false });

// ── sell: the patient and the package, then the invoice is made ──
const selling = ref(false);
const patient = ref(null);
const sale = reactive({ package_id: '', quantity: 1 });
const forSale = computed(() => props.templates.filter((k) => k.is_active));
const chosen = computed(() => forSale.value.find((k) => k.id === Number(sale.package_id)));
const startSell = () => { patient.value = null; sale.package_id = ''; sale.quantity = 1; selling.value = true; };
const busy = ref(false);
const sell = () => busy.value || router.post('/packages/sell', { patient_id: patient.value.id, package_id: sale.package_id, quantity: sale.quantity }, { onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (selling.value = false) });

// ── a session given ──
const giving = ref(null);
const sf = useForm({ performed_on: today(), doctor_id: '', notes: '' });
const startSession = (p) => { giving.value = p; Object.assign(sf, { performed_on: today(), doctor_id: '', notes: '' }); sf.clearErrors(); };
const give = () => sf.post(`/packages/${giving.value.id}/sessions`, { preserveScroll: true, onSuccess: () => (giving.value = null) });

// ── what is for sale ──
const editing = ref(null);          // 'new' or a template
const tf = useForm({ name: '', name_ar: '', service_id: '', sessions: 6, price: '', validity_days: '', is_active: true, notes: '' });
const startTemplate = (k) => {
    tf.clearErrors();
    editing.value = k ?? 'new';
    Object.assign(tf, k ? { name: k.name, name_ar: k.name_ar ?? '', service_id: k.service?.id ?? '', sessions: k.sessions, price: k.price, validity_days: k.validity_days ?? '', is_active: k.is_active, notes: k.notes ?? '' }
        : { name: '', name_ar: '', service_id: '', sessions: 6, price: '', validity_days: '', is_active: true, notes: '' });
};
const regular = computed(() => { const s = props.services.find((x) => x.id === Number(tf.service_id)); return s ? Math.round(s.price * (Number(tf.sessions) || 0) * 100) / 100 : null; });
const saveTemplate = () => {
    const opts = { preserveScroll: true, onSuccess: () => (editing.value = null) };
    editing.value === 'new' ? tf.post('/package-templates', opts) : tf.put(`/package-templates/${editing.value.id}`, opts);
};
const saving = (k) => (k.regular_price > 0 && k.price < k.regular_price ? Math.round((1 - k.price / k.regular_price) * 100) : 0);
</script>

<template>
    <Head :title="t('pk_title')" />
    <PageHeader :title="t('pk_title')" :subtitle="t('pk_sub')">
        <button v-if="tab === 'catalog' && can_manage" type="button" class="btn line" @click="startTemplate()"><Icon name="plus" size="sm" />{{ t('pk_cat_new') }}</button>
        <button type="button" class="btn" @click="startSell"><Icon name="plus" size="sm" />{{ t('pk_sell') }}</button>
    </PageHeader>

    <div class="tabs" role="tablist">
        <button type="button" role="tab" :class="{ on: tab === 'sold' }" :aria-selected="tab === 'sold'" @click="tabTo('sold')">{{ t('pk_tab_sold') }}</button>
        <button type="button" role="tab" :class="{ on: tab === 'catalog' }" :aria-selected="tab === 'catalog'" @click="tabTo('catalog')">{{ t('pk_tab_catalog') }}</button>
    </div>

    <template v-if="tab === 'sold'">
        <div class="tiles">
            <Tile :label="t('pk_t_active')" :value="tiles.active" icon="layers" color="blue" />
            <Tile :label="t('pk_t_sessions')" :value="tiles.sessions" icon="repeat" color="teal" />
            <Tile :label="t('pk_t_unearned')" :value="`${compact(tiles.unearned)} ${currency}`" icon="wallet" color="amber" :note="t('pk_t_unearned_note')" />
        </div>
        <div class="toolbar">
            <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('pk_search')" :aria-label="t('pk_search')" @input="typing"></div>
            <div class="chips"><button v-for="k in FILTERS" :key="k" type="button" class="chip" :class="{ on: on(k) }" @click="pick(k)">{{ t('pk_f_' + k) }} <span class="n">{{ counts[k] }}</span></button></div>
        </div>
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('pk_col_package') }}</th><th>{{ t('pk_col_patient') }}</th><th>{{ t('pk_col_sessions') }}</th><th class="num">{{ t('pk_col_paid') }}</th><th>{{ t('pk_col_status') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="p in packages.data" :key="p.id" class="rowlink" @click="router.visit(`/packages/${p.id}`)">
                        <td><Link :href="`/packages/${p.id}`" class="b" @click.stop>{{ nm(p) }}</Link><div class="xs mute" dir="ltr">{{ p.number }}</div></td>
                        <td><b>{{ pn(p.patient) }}</b><div class="xs mute" dir="ltr">{{ p.patient.code }}</div></td>
                        <td><div style="min-width:150px"><div class="small b" dir="ltr">{{ p.used }} / {{ p.total }}</div><div class="pbar mt2"><i :style="{ width: (p.total ? p.used / p.total * 100 : 0) + '%' }"></i></div></div></td>
                        <td class="num" dir="ltr">{{ money(p.paid) }} / {{ money(p.price) }}</td>
                        <td><span class="bd" :class="badge(p.state)">{{ t('pk_state_' + p.state) }}</span><span v-if="p.time_up" class="bd bad nodot" style="margin-inline-start:6px">{{ t('pk_time_up') }}</span>
                            <div v-if="p.expires_on && p.status === 'active'" class="xs mute" dir="ltr">{{ t('pk_expires', { date: p.expires_on }) }}</div></td>
                        <td class="num" @click.stop>
                            <button v-if="p.can_session" type="button" class="btn soft xs" @click="startSession(p)">{{ t('pk_record') }}</button>
                            <span v-else-if="p.blocked_unpaid" class="xs mute">{{ t('pk_allowed', { n: p.allowed }) }}</span>
                        </td>
                    </tr>
                    <tr v-if="!packages.data.length"><td colspan="6" class="mute" style="text-align:center;padding:32px">{{ t('pk_none') }}</td></tr>
                </tbody>
            </table>
            <Pager :data="packages" />
        </div>
    </template>

    <template v-else>
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('pk_cat_name') }}</th><th>{{ t('pk_cat_service') }}</th><th class="num">{{ t('pk_cat_sessions') }}</th><th class="num">{{ t('pk_cat_price') }}</th><th>{{ t('pk_cat_validity') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="k in templates" :key="k.id" :class="{ 'is-off': !k.is_active }">
                        <td><b>{{ nm(k) }}</b><span v-if="!k.is_active" class="bd mute nodot" style="margin-inline-start:6px">{{ t('pk_cat_off') }}</span><div v-if="k.notes" class="xs mute">{{ k.notes }}</div></td>
                        <td>{{ k.service ? nm(k.service) : '—' }}</td>
                        <td class="num">{{ k.sessions }}</td>
                        <td class="num" dir="ltr"><b>{{ money(k.price) }}</b><div v-if="k.regular_price" class="xs mute">{{ t('pk_cat_regular', { amount: money(k.regular_price) }) }}<template v-if="saving(k)"> · {{ t('pk_cat_saving', { n: saving(k) }) }}</template></div></td>
                        <td>{{ k.validity_days ?? t('pk_never') }}</td>
                        <td class="num"><button v-if="can_manage" type="button" class="btn ghost xs" @click="startTemplate(k)">{{ t('pk_cat_edit') }}</button></td>
                    </tr>
                    <tr v-if="!templates.length"><td colspan="6" class="mute" style="text-align:center;padding:32px">{{ t('pk_cat_none') }}</td></tr>
                </tbody>
            </table>
        </div>
    </template>

    <!-- sell -->
    <Modal v-if="selling" @close="selling = false">
        <form class="mdl" @submit.prevent="sell" novalidate>
            <div class="mh"><h3>{{ t('pk_sell_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="selling = false"><Icon name="x" /></button></div>
            <div class="mc">
                <PatientPicker v-model="patient" search-url="/billing/patients" /><FieldError of="patient_id" />
                <div class="form mt">
                    <div class="fld"><label>{{ t('pk_pick_package') }}</label>
                        <select v-model="sale.package_id" class="inp"><option value="">—</option><option v-for="k in forSale" :key="k.id" :value="k.id">{{ nm(k) }} — {{ money(k.price) }} {{ currency }}</option></select><FieldError of="package_id" /></div>
                    <div class="fld"><label>{{ t('pk_quantity') }}</label><input v-model.number="sale.quantity" class="inp" type="number" min="1" max="20" dir="ltr"><FieldError of="quantity" /></div>
                </div>
                <div v-if="chosen" class="small mute" style="margin-top:8px">{{ t('pk_price_for', { n: chosen.sessions }) }}: <b dir="ltr">{{ money(chosen.price * (sale.quantity || 1)) }} {{ currency }}</b></div>
                <div class="note info" style="margin-top:12px"><Icon name="info" size="sm" /><span>{{ t('pk_sell_note') }}</span></div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="selling = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!patient || !sale.package_id || busy">{{ t('pk_sell_go') }}</button></div>
        </form>
    </Modal>

    <!-- a session -->
    <Modal v-if="giving" @close="giving = null">
        <form class="mdl" @submit.prevent="give" novalidate>
            <div class="mh"><h3>{{ t('pk_session_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="giving = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="row mb"><b>{{ nm(giving) }}</b><span class="sp"></span><span class="small mute" dir="ltr">{{ t('pk_session_n', { n: giving.used + 1 }) }} / {{ giving.total }}</span></div>
                <div class="form">
                    <div class="fld"><label>{{ t('pk_performed_on') }}</label><input v-model="sf.performed_on" class="inp" type="date" dir="ltr"><div v-if="sf.errors.performed_on" class="err">{{ sf.errors.performed_on }}</div></div>
                    <div class="fld"><label>{{ t('pk_doctor') }}</label><select v-model="sf.doctor_id" class="inp"><option value="">—</option><option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option></select><FieldError of="doctor_id" /></div>
                    <div class="fld full"><label>{{ t('pk_notes') }}</label><input v-model="sf.notes" class="inp"><FieldError of="notes" /></div>
                </div>
                <div class="small mute" style="margin-top:10px">{{ t('pk_session_value', { amount: `${money(giving.next_value)} ${currency}` }) }}</div>
                <div v-if="sf.errors.package" class="err" style="margin-top:8px">{{ sf.errors.package }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="giving = null">{{ t('cancel') }}</button><button class="btn green" type="submit" :disabled="sf.processing"><Icon name="check" size="sm" />{{ t('pk_record') }}</button></div>
        </form>
    </Modal>

    <!-- what is for sale -->
    <Modal v-if="editing" @close="editing = null">
        <form class="mdl w" @submit.prevent="saveTemplate" novalidate>
            <div class="mh"><h3>{{ editing === 'new' ? t('pk_cat_new') : t('pk_cat_edit') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="editing = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="form">
                    <div class="fld"><label>{{ t('pk_cat_name') }}</label><input v-model="tf.name" class="inp"><div v-if="tf.errors.name" class="err">{{ tf.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('pk_cat_name_ar') }}</label><input v-model="tf.name_ar" class="inp" dir="rtl"><FieldError of="name_ar" /></div>
                    <div class="fld"><label>{{ t('pk_cat_service') }}</label><select v-model="tf.service_id" class="inp"><option value="">—</option><option v-for="s in services" :key="s.id" :value="s.id">{{ nm(s) }} — {{ money(s.price) }}</option></select><div v-if="tf.errors.service_id" class="err">{{ tf.errors.service_id }}</div></div>
                    <div class="fld"><label>{{ t('pk_cat_sessions') }}</label><input v-model.number="tf.sessions" class="inp" type="number" min="1" max="200" dir="ltr"><div v-if="tf.errors.sessions" class="err">{{ tf.errors.sessions }}</div></div>
                    <div class="fld"><label>{{ t('pk_cat_price') }} ({{ currency }})</label><input v-model="tf.price" class="inp" type="number" min="0" step="0.01" dir="ltr"><div v-if="regular" class="hint">{{ t('pk_cat_regular', { amount: money(regular) }) }}</div><div v-if="tf.errors.price" class="err">{{ tf.errors.price }}</div></div>
                    <div class="fld"><label>{{ t('pk_cat_validity') }}</label><input v-model="tf.validity_days" class="inp" type="number" min="1" dir="ltr"><div class="hint">{{ t('pk_cat_validity_hint') }}</div><FieldError of="validity_days" /></div>
                    <div class="fld"><label>{{ t('pk_cat_active') }}</label><button type="button" class="sw" :class="{ on: tf.is_active }" role="switch" :aria-checked="tf.is_active" :aria-label="t('pk_cat_active')" @click="tf.is_active = !tf.is_active"></button></div>
                    <div class="fld full"><label for="pk-notes">{{ t('pk_notes') }}</label><textarea id="pk-notes" v-model="tf.notes" class="inp"></textarea><div v-if="tf.errors.notes" class="err">{{ tf.errors.notes }}</div></div>
                </div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="editing = null">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="tf.processing">{{ t('pk_cat_save') }}</button></div>
        </form>
    </Modal>
</template>
