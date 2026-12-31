<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Person from '@/Components/Person.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ entries: Array, tiles: Object, expected: Array, doctors: Array, services: Array, now: Number, prefill: Object, can_clinical: { type: Boolean, default: false }, can_invoices: { type: Boolean, default: false } });
const { t, nm, pn, tt } = useT();

const STAGES = [
    ['waiting', 'amber', 'warn'], ['vitals', 'teal', 'teal'], ['inconsult', 'violet', 'vio'], ['billing', 'blue', 'info'], ['done', 'green', 'ok'],
];
const inStage = (k) => props.entries.filter((e) => e.status === k);

// ── minutes waited: the server's clock at load, kept moving here ──
const loadedAt = Date.now();
const tick = ref(loadedAt);
const serverNow = computed(() => props.now + (tick.value - loadedAt));
const waited = (e) => Math.max(0, Math.floor((serverNow.value - Date.parse(e.arrived_at)) / 60000));
const isLong = (m) => m > 20;

let clock; let refresh;
onMounted(() => {
    clock = setInterval(() => { tick.value = Date.now(); }, 15000);
    refresh = setInterval(() => router.reload({ only: ['entries', 'tiles', 'expected', 'now'], preserveScroll: true }), 30000);
});
onBeforeUnmount(() => { clearInterval(clock); clearInterval(refresh); });

// ── moving people on ──
const move = (e) => router.post(`/queue/${e.id}/move`, { from: e.status }, { preserveScroll: true });
const openVisit = (e) => router.post(`/queue/${e.id}/visit`);
const leave = (e) => router.post(`/queue/${e.id}/leave`, {}, { preserveScroll: true });
const checkIn = (a) => router.post('/queue/checkin', { appointment_id: a.id }, { preserveScroll: true });

// ── walk-in ──
const open = ref(false);
const patient = ref(null);
const form = useForm({ patient_id: null, doctor_id: props.doctors[0]?.id ?? '', service_id: '' });
const here = () => (props.doctors.find((d) => !d.on_leave) ?? props.doctors[0])?.id ?? '';
const away = computed(() => props.doctors.find((d) => d.id === form.doctor_id)?.on_leave);
const startWalkin = (p = null) => { patient.value = p; form.reset(); form.clearErrors(); form.doctor_id = here(); open.value = true; };
const submit = () => { form.patient_id = patient.value?.id ?? null; form.post('/queue/checkin', { preserveScroll: true, onSuccess: () => (open.value = false) }); };
if (props.prefill) startWalkin(props.prefill);   // arriving from "Save and check in now"
</script>

<template>
    <Head :title="t('qu_title')" />
    <PageHeader :title="t('qu_title')" :subtitle="t('qu_sub')">
        <button type="button" class="btn" :disabled="!doctors.length" @click="startWalkin()"><Icon name="plus" size="sm" />{{ t('qu_walkin') }}</button>
    </PageHeader>

    <div v-if="!doctors.length" class="note"><Icon name="info" size="sm" /><span>{{ t('qu_no_doctors') }}</span></div>

    <div class="tiles">
        <Tile :label="t('qu_tile_waiting')" :value="tiles.waiting" icon="clock" color="amber" :note="t('qu_tile_longest', { n: tiles.longest })" />
        <Tile :label="t('qu_tile_inconsult')" :value="tiles.inconsult" icon="steth" color="violet" />
        <Tile :label="t('qu_tile_billing')" :value="tiles.billing" icon="cash" color="teal" />
        <Tile :label="t('qu_tile_done')" :value="tiles.done" icon="check" color="green" />
    </div>

    <div class="qboard">
        <div v-for="[k, c, badge] in STAGES" :key="k" class="col" style="gap:10px;min-width:0">
            <div class="row"><span class="bd" :class="badge">{{ t('qu_col_' + k) }}</span><span class="small mute">{{ inStage(k).length }}</span></div>

            <section v-for="e in inStage(k)" :key="e.id" class="card qcard" :style="{ '--acc': `var(--${c})` }">
                <Link :href="`/patients/${e.patient.id}`" class="qlink"><Person :name="pn(e.patient)" :idx="e.patient.id"><template #sub><span dir="ltr">{{ e.patient.code }}</span></template></Person></Link>
                <div class="row small mt2" style="gap:6px"><span class="mute"><Icon name="steth" size="sm" /> {{ nm(e.doctor) }}</span></div>
                <div class="row small" style="gap:6px;flex-wrap:wrap">
                    <span class="mute" style="white-space:nowrap"><Icon name="clock" size="sm" /> <span dir="ltr">{{ e.arrived }}</span>
                        <template v-if="k !== 'done'"> · <b :class="{ neg: isLong(waited(e)) }">{{ t('qu_min', { n: waited(e) }) }}</b></template></span>
                    <span v-if="e.walkin" class="bd mute nodot">{{ t('qu_walkin_badge') }}</span>
                    <span v-if="e.elsewhere" class="bd mute nodot" data-elsewhere>{{ nm(e.elsewhere) }}</span>
                </div>
                <div v-if="e.service" class="xs mute" style="margin-top:2px">{{ nm(e.service) }}</div>
                <button v-if="can_clinical && (k === 'vitals' || k === 'inconsult')" type="button" class="btn line sm mt2" style="width:100%" @click="openVisit(e)">{{ k === 'vitals' ? t('qu_record_vitals') : t('qu_open_visit') }}</button>
                <Link v-if="can_invoices && e.invoice_id && (k === 'billing' || k === 'done')" :href="`/invoices/${e.invoice_id}`" class="btn line sm mt2" style="width:100%">{{ t('qu_open_invoice') }}</Link>
                <button v-if="can_clinical && (k === 'billing' || k === 'done')" type="button" class="btn ghost xs" style="width:100%;margin-top:4px" @click="openVisit(e)">{{ t('qu_open_visit') }}</button>
                <button v-if="k !== 'done'" type="button" class="btn soft sm mt2" style="width:100%" @click="move(e)">{{ t('qu_act_' + k) }} <Icon name="chevr" size="sm" class="flip" /></button>
                <button v-if="k === 'waiting' || k === 'vitals'" type="button" class="btn ghost xs" style="width:100%;margin-top:4px" @click="leave(e)">{{ t('qu_remove') }}</button>
            </section>

            <div v-if="!inStage(k).length" class="faint small qempty">{{ t('qu_empty') }}</div>
        </div>
    </div>

    <Card :title="t('qu_expected')" :sub="t('qu_expected_sub')" acc="blue" class="mt">
        <div class="col" style="gap:6px">
            <div v-for="a in expected" :key="a.id" class="row listrow">
                <Person :name="pn(a.patient)" :idx="a.patient.id"><template #sub><span dir="ltr">{{ a.time }}</span> · {{ nm(a.doctor) }}<template v-if="a.service"> · {{ nm(a.service) }}</template></template></Person>
                <span class="sp"></span>
                <span v-if="a.late" class="bd warn nodot">{{ t('qu_late') }}</span>
                <span v-if="a.elsewhere" class="bd mute nodot" data-elsewhere>{{ nm(a.elsewhere) }}</span>
                <button v-else type="button" class="btn soft xs" @click="checkIn(a)">{{ t('qu_checkin') }}</button>
            </div>
            <span v-if="!expected.length" class="mute">{{ t('qu_expected_none') }}</span>
        </div>
    </Card>

    <Modal v-if="open" @close="open = false">
        <form class="mdl" @submit.prevent="submit" novalidate>
            <div class="mh"><h3>{{ t('qu_form_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc">
                <p class="small mute" style="margin-bottom:12px">{{ t('qu_form_sub') }}</p>
                <div class="form">
                    <div class="fld full"><label>{{ t('ap_patient') }}</label><PatientPicker v-model="patient" /><div v-if="form.errors.patient_id" class="err">{{ form.errors.patient_id }}</div></div>
                    <div class="fld"><label>{{ t('qu_doctor') }}</label>
                        <select v-model="form.doctor_id" class="inp"><option v-for="d in doctors" :key="d.id" :value="d.id">{{ nm(d) }}<template v-if="d.specialty"> · {{ tt(d.specialty, d.specialty_ar) }}</template></option></select>
                        <div v-if="form.errors.doctor_id" class="err">{{ form.errors.doctor_id }}</div>
                        <div v-if="away" class="hint" role="status" data-away>{{ t('qu_on_leave') }}</div></div>
                    <div class="fld"><label>{{ t('qu_service') }}</label>
                        <select v-model="form.service_id" class="inp"><option value="">{{ t('ap_service_none') }}</option><option v-for="s in services" :key="s.id" :value="s.id">{{ nm(s) }}</option></select><FieldError of="service_id" /></div>
                </div>
            </div>
            <div class="mf">
                <button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="!patient || !form.doctor_id || form.processing">{{ t('qu_checkin_btn') }}</button>
            </div>
        </form>
    </Modal>
</template>
