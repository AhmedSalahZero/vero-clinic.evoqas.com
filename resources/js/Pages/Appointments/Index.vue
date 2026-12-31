<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Person from '@/Components/Person.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import AppointmentModal from '@/Components/AppointmentModal.vue';
import { useT } from '@/composables/useT';

const props = defineProps({
    date: String, today: String, view: String, week_days: Array, doctors: Array, hours: Object, appointments: Array, week: Object,
    noshows: Array, waiting: Array, services: Array, branch_list: Array, current_branch: Number, insurance_on: Boolean, prefill: Object,
    can_checkin: { type: Boolean, default: false }, branch_locked: { type: Boolean, default: false },
});
const { t, tt, nm, pn, isAr } = useT();

// An hour is 64 px. Short appointments in a row need more, or their cards cover each other: 25 px from one start to the next. A no-show keeps its card but asks for no room.
const hourPx = computed(() => {
    const starts = {};
    for (const a of props.appointments.filter((x) => x.status !== 'noshow')) (starts[a.doctor_id] ??= []).push(mins(a.time));
    const steps = Object.values(starts).flatMap((s) => s.sort((x, y) => x - y).slice(1).map((m, k) => m - s[k])).filter((n) => n >= 5 && n < 20);
    return steps.length ? (25 * 60) / Math.min(...steps) : 64;
});
const hourList = computed(() => Array.from({ length: Math.max(1, props.hours.to - props.hours.from) }, (_, k) => props.hours.from + k));
const pad = (n) => String(n).padStart(2, '0');
const mins = (hhmm) => { const [h, m] = hhmm.split(':').map(Number); return h * 60 + m; };
const clock = (m) => `${pad(Math.floor(m / 60))}:${pad(m % 60)}`;

// ── dates ──
const loc = computed(() => (isAr() ? 'ar-EG-u-nu-latn' : 'en-GB'));
const fmt = (iso, opts) => new Intl.DateTimeFormat(loc.value, { timeZone: 'UTC', ...opts }).format(new Date(`${iso}T00:00:00Z`));
const dateLabel = computed(() => fmt(props.date, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }));
const shift = (days) => { const d = new Date(`${props.date}T00:00:00Z`); d.setUTCDate(d.getUTCDate() + days); return d.toISOString().slice(0, 10); };
const go = (date, view = props.view) => router.get('/appointments', { date, view: view === 'week' ? 'week' : undefined }, { preserveScroll: true, replace: true });
const step = computed(() => (props.view === 'week' ? 7 : 1));
const isToday = computed(() => props.date === props.today);

// ── the calendar ──
const initials = (name) => (name || '?').replace(/^(Dr\.|د\.)\s*/, '').split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase();
const apps = (d, h) => props.appointments.filter((a) => a.doctor_id === d.id && Number(a.time.slice(0, 2)) === h);
const isOff = (d, h) => !d.windows.some(([a, b]) => mins(a) < (h + 1) * 60 && mins(b) > h * 60);
// the part of a working hour that is not worked: a short break, or a day that starts at half past
const gaps = (d, h) => {
    const out = [];
    let at = h * 60;
    for (const [a, b] of d.windows.map((w) => w.map(mins)).filter(([a, b]) => a < (h + 1) * 60 && b > h * 60)) {
        if (a > at) out.push([at, a]);
        at = b;
    }
    if (at < (h + 1) * 60) out.push([at, (h + 1) * 60]);
    return out.map(([a, b]) => ({ top: `${((a - h * 60) / 60) * hourPx.value}px`, height: `${((b - a) / 60) * hourPx.value}px` }));
};
const color = (a, d) => (a.status === 'noshow' ? 'var(--red)' : a.status === 'done' ? 'var(--green)' : a.status === 'inconsult' ? 'var(--violet)' : `var(--${d.color})`);
const style = (a, d) => {
    const height = Math.max(22, (a.duration / 60) * hourPx.value - 3);
    return { '--c': color(a, d), top: `${(Number(a.time.slice(3)) / 60) * hourPx.value + 1}px`, height: `${height}px`, ...(height < 30 ? { paddingBlock: 0 } : {}) };   // one line of text needs the whole of a short card
};
const docOf = (id) => props.doctors.find((d) => d.id === id);

// The red "now" line, only on today.
const nowMin = ref(0);
const tick = () => { const n = new Date(); nowMin.value = n.getHours() * 60 + n.getMinutes(); };
let clockTimer;
onMounted(() => { tick(); clockTimer = setInterval(tick, 60000); });
onBeforeUnmount(() => clearInterval(clockTimer));
const nowHour = computed(() => (isToday.value ? Math.floor(nowMin.value / 60) : -1));
const nowTop = computed(() => `${((nowMin.value % 60) / 60) * hourPx.value}px`);

// ── booking and changing ──
const booking = ref(null);   // the object the modal starts from, or null when closed
const blank = (extra = {}) => ({ date: props.date, ...extra });
const openBook = (extra = {}) => { booking.value = blank(extra); };
// a doctor of another branch is shown for the appointment they have here, and takes no new one
const bookable = computed(() => props.doctors.filter((d) => d.bookable !== false));
const slotClick = (d, h) => {
    if (isOff(d, h) || d.bookable === false) return;
    const first = Math.min(...d.windows.filter(([, b]) => mins(b) > h * 60).map(([a]) => Math.max(mins(a), h * 60)));
    openBook({ doctor_id: d.id, time: clock(first) });
};
const editAppointment = (a) => { details.value = null; booking.value = { id: a.id, patient: a.patient, doctor_id: a.doctor_id, date: a.date, time: a.time, duration: a.duration, service_id: a.service_id, service: a.service, branch_id: a.branch_id, branch: a.branch, notes: a.notes, reminder: a.reminder }; };
const rebook = (n) => openBook({ patient: n.patient, doctor_id: n.doctor_id });
const offer = (w) => openBook({ patient: w.patient, doctor_id: w.doctor_id, doctor: w.doctor, waiting_id: w.id });

if (props.prefill) booking.value = blank({ patient: props.prefill });   // arriving from "Save and book" or a patient profile

// ── the details window ──
const details = ref(null);
const cancelling = ref(false);
const cancelForm = useForm({ reason: '' });
const open = (a) => { details.value = a; cancelling.value = false; cancelForm.reset(); };
const started = (a) => new Date(`${a.date}T${a.time}:00`) <= new Date();
const post = (url) => router.post(url, {}, { preserveScroll: true, onSuccess: () => (details.value = null) });
const checkIn = (a) => router.post('/queue/checkin', { appointment_id: a.id }, { preserveScroll: true, onSuccess: () => (details.value = null) });
const doCancel = () => cancelForm.post(`/appointments/${details.value.id}/cancel`, { preserveScroll: true, onSuccess: () => (details.value = null) });
const statusBadge = (s) => ({ booked: 'info', arrived: 'teal', inconsult: 'vio', done: 'ok', noshow: 'bad', cancelled: 'mute' }[s] ?? 'mute');

// ── waiting list ──
const addingWait = ref(false);
const wpatient = ref(null);
const wf = useForm({ patient_id: null, doctor_id: '', note: '' });
const startWait = () => { wpatient.value = null; wf.reset(); wf.clearErrors(); addingWait.value = true; };
const saveWait = () => { wf.patient_id = wpatient.value?.id ?? null; wf.post('/appointments/waiting', { preserveScroll: true, onSuccess: () => (addingWait.value = false) }); };
const removeWait = (w) => router.delete(`/appointments/waiting/${w.id}`, { preserveScroll: true });
const markCalled = (n) => router.post(`/appointments/${n.id}/called`, {}, { preserveScroll: true });

const weekCount = (d, day) => props.week?.[d.id]?.[day.date] ?? 0;
const weekBadge = (n) => (n === 0 ? 'mute' : n > 9 ? 'warn' : 'info');
</script>

<template>
    <Head :title="t('ap_title')" />
    <PageHeader :title="t('ap_title')" :subtitle="dateLabel">
        <div class="seg">
            <button type="button" :class="{ on: view === 'day' }" @click="go(date, 'day')">{{ t('ap_view_day') }}</button>
            <button type="button" :class="{ on: view === 'week' }" @click="go(date, 'week')">{{ t('ap_view_week') }}</button>
        </div>
        <div class="datenav">
            <button type="button" class="ib" :aria-label="t('previous')" @click="go(shift(-step))"><Icon :name="isAr() ? 'chevr' : 'chevl'" /></button>
            <input type="date" class="inp" :value="date" :aria-label="t('ap_date')" dir="ltr" @change="go($event.target.value)">
            <button type="button" class="ib" :aria-label="t('next')" @click="go(shift(step))"><Icon :name="isAr() ? 'chevl' : 'chevr'" /></button>
            <button v-if="!isToday" type="button" class="btn line sm" @click="go(today)">{{ t('ap_today') }}</button>
        </div>
        <button type="button" class="btn" :disabled="!bookable.length" @click="openBook()"><Icon name="plus" size="sm" />{{ t('ap_book') }}</button>
    </PageHeader>

    <div v-if="!doctors.length" class="note"><Icon name="info" size="sm" /><span>{{ t('ap_no_doctors') }}</span></div>

    <div class="legend">
        <span v-for="[c, k] in [['var(--c1)', 'booked'], ['var(--violet)', 'inconsult'], ['var(--green)', 'done'], ['var(--red)', 'noshow']]" :key="k"><i :style="{ background: c }"></i>{{ t('ap_legend_' + k) }}</span>
        <span v-if="view === 'day'" class="faint">{{ t('ap_legend_hint') }}</span>
    </div>

    <!-- Day: a column per doctor -->
    <div v-if="view === 'day' && doctors.length" class="cal" :style="{ '--n': doctors.length }">
        <div class="hd"></div>
        <div v-for="d in doctors" :key="d.id" class="hd">
            <div class="row">
                <span class="av s" :style="{ background: `var(--${d.color})` }">{{ initials(nm(d)) }}</span>
                <div style="min-width:0"><div>{{ nm(d) }}</div>
                    <div class="xs mute" style="font-weight:400"><template v-if="d.on_leave">{{ t('ap_on_leave') }}</template><template v-else-if="!d.works">{{ t('ap_day_off') }}</template><template v-else>{{ tt(d.specialty, d.specialty_ar) }}</template></div></div>
            </div>
        </div>
        <template v-for="h in hourList" :key="h">
            <div class="tm" dir="ltr" :style="{ height: `${hourPx}px` }">{{ pad(h) }}:00</div>
            <div v-for="d in doctors" :key="d.id" class="cl" :class="{ off: isOff(d, h) || d.bookable === false }" :style="{ height: `${hourPx}px` }" @click="slotClick(d, h)">
                <template v-if="!isOff(d, h) && d.bookable !== false"><i v-for="(g, k) in gaps(d, h)" :key="k" class="gap" :style="g"></i></template>
                <div v-if="h === nowHour" class="now-line" :style="{ top: nowTop }"></div>
                <button v-for="a in apps(d, h)" :key="a.id" type="button" class="ap" :style="style(a, d)" :title="`${a.time} · ${pn(a.patient)}`" @click.stop="open(a)">
                    <b>{{ a.time }} {{ pn(a.patient) }}</b>
                    <span v-if="a.duration >= 40 && a.service">{{ nm(a.service) }}</span>
                </button>
            </div>
        </template>
    </div>

    <!-- Week: how busy each doctor is each day -->
    <Card v-if="view === 'week' && doctors.length" pad0>
        <div class="tw" style="border:0;box-shadow:none">
            <table class="tbl">
                <thead><tr><th>{{ t('ap_doctor') }}</th>
                    <th v-for="d in week_days" :key="d.date" class="num" :class="{ 'is-today': d.date === today }">{{ fmt(d.date, { weekday: 'short' }) }} {{ d.date.slice(8) }}</th></tr></thead>
                <tbody>
                    <tr v-for="d in doctors" :key="d.id">
                        <td><Person :name="nm(d)" :sub="tt(d.specialty, d.specialty_ar)" :idx="d.id" /></td>
                        <td v-for="day in week_days" :key="day.date" class="num">
                            <button type="button" class="bd nodot daycell" :class="weekBadge(weekCount(d, day))" @click="go(day.date, 'day')">{{ weekCount(d, day) === 0 ? '—' : weekCount(d, day) }}</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Card>

    <div class="grid g2 mt">
        <Card :title="t('ap_waiting')" acc="amber">
            <template #acts><button type="button" class="btn line xs" @click="startWait"><Icon name="plus" size="sm" />{{ t('ap_waiting_add') }}</button></template>
            <div class="col" style="gap:6px">
                <div v-for="w in waiting" :key="w.id" class="row listrow">
                    <Person :name="pn(w.patient)" :idx="w.patient.id"><template #sub>{{ w.doctor ? nm(w.doctor) : t('ap_waiting_any') }}<template v-if="w.note"> — {{ w.note }}</template></template></Person>
                    <span class="sp"></span>
                    <button type="button" class="btn soft xs" @click="offer(w)">{{ t('ap_offer') }}</button>
                    <button type="button" class="ib" :aria-label="t('ap_waiting_remove')" @click="removeWait(w)"><Icon name="x" size="sm" /></button>
                </div>
                <span v-if="!waiting.length" class="mute">{{ t('ap_waiting_empty') }}</span>
            </div>
        </Card>

        <Card :title="t('ap_noshows')" acc="red">
            <div class="col" style="gap:6px">
                <div v-for="n in noshows" :key="n.id" class="row listrow">
                    <Person :name="pn(n.patient)" :idx="n.patient.id"><template #sub><span dir="ltr">{{ n.time }}</span> · {{ nm(n.doctor) }}</template></Person>
                    <span class="sp"></span>
                    <span v-if="n.elsewhere" class="bd mute nodot" data-elsewhere>{{ nm(n.elsewhere) }}</span>
                    <span v-if="n.called" class="bd ok nodot">{{ t('ap_called') }}</span>
                    <template v-else>
                        <a :href="`tel:${n.patient.phone}`" class="btn soft xs"><Icon name="phone" size="sm" />{{ t('ap_call') }}</a>
                        <button type="button" class="btn line xs" @click="markCalled(n)">{{ t('ap_mark_called') }}</button>
                    </template>
                    <button type="button" class="btn ghost xs" @click="rebook(n)">{{ t('ap_rebook') }}</button>
                </div>
                <span v-if="!noshows.length" class="mute">{{ t('ap_noshows_empty') }}</span>
            </div>
        </Card>
    </div>

    <!-- Book or change -->
    <AppointmentModal v-if="booking" :key="JSON.stringify([booking.id, booking.doctor_id, booking.time, booking.waiting_id, booking.patient?.id])" :initial="booking" :doctors="doctors" :services="services" :branch_list="branch_list"
        :insurance-on="insurance_on" :current-branch="current_branch" :branch-locked="branch_locked" @close="booking = null" />

    <!-- One appointment -->
    <Modal v-if="details" @close="details = null">
        <div class="mdl">
            <div class="mh"><h3>{{ t('ap_details') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="details = null"><Icon name="x" /></button></div>
            <div class="mc">
                <Person :name="pn(details.patient)" :idx="details.patient.id"><template #sub><span dir="ltr">{{ details.patient.code }} · {{ details.patient.phone }}</span></template></Person>
                <dl class="kv" style="margin-top:14px">
                    <dt>{{ t('ap_doctor') }}</dt><dd>{{ nm(docOf(details.doctor_id)) }}</dd>
                    <dt>{{ t('ap_date') }}</dt><dd dir="ltr">{{ details.date }} · {{ details.time }} · {{ t('ap_min', { n: details.duration }) }}</dd>
                    <template v-if="details.elsewhere"><dt>{{ t('ap_branch') }}</dt><dd data-elsewhere>{{ nm(details.elsewhere) }}</dd></template>
                    <template v-if="details.service"><dt>{{ t('ap_service') }}</dt><dd>{{ nm(details.service) }}</dd></template>
                    <dt>{{ t('status') }}</dt><dd><span class="bd" :class="statusBadge(details.status)">{{ t('ap_status_' + details.status) }}</span></dd>
                    <template v-if="details.notes"><dt>{{ t('ap_notes') }}</dt><dd>{{ details.notes }}</dd></template>
                </dl>
                <div v-if="details.status === 'arrived'" class="note ok" style="margin:14px 0 0"><Icon name="check" size="sm" /><span>{{ t('ap_arrived_note') }}</span></div>
                <div v-if="cancelling" class="form" style="margin-top:14px">
                    <div class="fld full"><label>{{ t('ap_cancel_reason') }}</label><input v-model="cancelForm.reason" class="inp"></div>
                </div>
            </div>
            <div class="mf">
                <Link :href="`/patients/${details.patient.id}`" class="btn ghost">{{ t('ap_open_patient') }}</Link>
                <Link v-if="details.status === 'arrived' && can_checkin" href="/queue" class="btn line">{{ t('ap_open_queue') }}</Link>
                <template v-if="details.status === 'booked' && !cancelling">
                    <button v-if="can_checkin && details.date === today && !details.elsewhere" type="button" class="btn soft" @click="checkIn(details)">{{ t('ap_checkin') }}</button>
                    <button type="button" class="btn line" @click="cancelling = true">{{ t('ap_cancel_appt') }}</button>
                    <button v-if="started(details)" type="button" class="btn line" @click="post(`/appointments/${details.id}/noshow`)">{{ t('ap_mark_noshow') }}</button>
                    <button type="button" class="btn" @click="editAppointment(details)">{{ t('ap_reschedule') }}</button>
                </template>
                <template v-else-if="cancelling">
                    <button type="button" class="btn line" @click="cancelling = false">{{ t('ap_keep') }}</button>
                    <button type="button" class="btn" :disabled="cancelForm.processing" @click="doCancel">{{ t('ap_confirm_cancel') }}</button>
                </template>
            </div>
        </div>
    </Modal>

    <!-- Add to the waiting list -->
    <Modal v-if="addingWait" @close="addingWait = false">
        <form class="mdl" @submit.prevent="saveWait" novalidate>
            <div class="mh"><h3>{{ t('ap_waiting_add') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="addingWait = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="form">
                <div class="fld full"><label>{{ t('ap_patient') }}</label><PatientPicker v-model="wpatient" /><div v-if="wf.errors.patient_id" class="err">{{ wf.errors.patient_id }}</div></div>
                <div class="fld"><label>{{ t('ap_doctor') }}</label>
                    <select v-model="wf.doctor_id" class="inp"><option value="">{{ t('ap_waiting_any') }}</option><option v-for="d in bookable" :key="d.id" :value="d.id">{{ nm(d) }}</option></select><div v-if="wf.errors.doctor_id" class="err">{{ wf.errors.doctor_id }}</div></div>
                <div class="fld"><label>{{ t('ap_waiting_note') }}</label><input v-model="wf.note" class="inp"></div>
            </div></div>
            <div class="mf">
                <button class="btn line" type="button" @click="addingWait = false">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="!wpatient || wf.processing">{{ t('save') }}</button>
            </div>
        </form>
    </Modal>
</template>
