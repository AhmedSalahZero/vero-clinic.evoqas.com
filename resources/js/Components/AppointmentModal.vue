<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';

// Book an appointment, or change one. Every change of doctor, day, time, length or patient is checked
// with the server at once: free, on leave, outside the working hours, or already taken.
const props = defineProps({
    initial: { type: Object, required: true },   // id? patient? doctor_id doctor? date time duration service_id branch_id notes reminder waiting_id
    doctors: Array, services: Array, branch_list: Array, insuranceOn: Boolean, currentBranch: { type: Number, default: null }, branchLocked: { type: Boolean, default: false },   // locked: the person books in their own branch
});
const emit = defineEmits(['close']);
const { t, tt, nm, pn } = useT();

const editing = !!props.initial.id;
const i = props.initial;

// the doctor a waiting patient asked for is offered too when the branch picked at the top is not his
const known = computed(() => (props.branchLocked || !i.doctor || props.doctors.some((d) => d.id === i.doctor.id) ? props.doctors : [...props.doctors, i.doctor]));
// the doctors who may be booked here, and the one an appointment being moved already has
const choices = computed(() => known.value.filter((d) => d.bookable !== false || (editing && d.id === i.doctor_id)));
// Another doctor never takes the place of the one who was asked for: the field is empty, and the person has to choose.
const offered = choices.value.some((d) => d.id === i.doctor_id);
const first = i.doctor_id ? (offered ? i.doctor_id : null) : choices.value[0]?.id ?? null;

const patient = ref(i.patient ?? null);
const form = useForm({
    patient_id: i.patient?.id ?? null, doctor_id: first, service_id: i.service_id ?? '',
    branch_id: i.branch_id ?? i.doctor?.branch_id ?? props.currentBranch ?? props.doctors.find((d) => d.id === first)?.branch_id ?? props.branch_list[0]?.id ?? '', date: i.date, time: i.time ?? '', duration_minutes: i.duration ?? 20,
    notes: i.notes ?? '', reminder: i.reminder ?? true, waiting_id: i.waiting_id ?? null,
});
watch(patient, (p) => { form.patient_id = p?.id ?? null; });

// What the appointment already has stays in the list, also after it was switched off.
const keep = (list, id, own) => (editing && own && !list.some((x) => x.id === id) ? [...list, { id, ...own, off: true }] : list);
const serviceList = computed(() => keep(props.services, i.service_id, i.service));
const branchList = computed(() => keep(props.branch_list, i.branch_id, i.branch));

const doctor = computed(() => known.value.find((d) => d.id === form.doctor_id));
const durations = computed(() => [...new Set([10, 15, 20, 30, 45, 60, 90, 120, Number(form.duration_minutes)])].filter(Boolean).sort((a, b) => a - b));

// A service brings its usual length.
watch(() => form.service_id, (id) => { const s = props.services.find((x) => x.id === Number(id)); if (s) form.duration_minutes = s.duration_minutes; });
// A doctor of one branch books at that branch.
watch(() => form.doctor_id, () => { if (doctor.value?.branch_id) form.branch_id = doctor.value.branch_id; });

// ── live check ──
const check = ref({ ok: null, problems: [], slots: [] });
const checking = ref(false);
let timer; let seq = 0;
const run = () => {
    clearTimeout(timer);
    if (!form.doctor_id || !form.date) return;
    timer = setTimeout(async () => {
        const my = ++seq;
        checking.value = true;
        try {
            const { data } = await window.axios.get('/appointments/availability', {
                params: { doctor_id: form.doctor_id, date: form.date, time: form.time || undefined, duration: form.duration_minutes, patient_id: form.patient_id || undefined, except: i.id || undefined },
            });
            if (my !== seq) return;
            check.value = data;
            // Nothing chosen yet: offer the first free time.
            if (!form.time && data.slots.length) form.time = data.slots[0];
        } catch (e) { /* the server checks again when saving */ } finally { if (my === seq) checking.value = false; }
    }, 200);
};
watch(() => [form.doctor_id, form.date, form.time, form.duration_minutes, form.patient_id], run, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));

const insuranceNote = computed(() => props.insuranceOn && patient.value && patient.value.payer_type !== 'cash');
// The same doctor, day, hour and length: nothing to ask about, the person writes a note.
const same = computed(() => editing && form.doctor_id === i.doctor_id && form.date === i.date && form.time === i.time && Number(form.duration_minutes) === Number(i.duration));
const canSave = computed(() => !!form.patient_id && !!form.doctor_id && !!form.time && !form.processing);

const submit = () => {
    const done = { preserveScroll: true, onSuccess: () => emit('close') };
    if (editing) form.patch(`/appointments/${i.id}`, done);
    else form.post('/appointments', done);
};
const title = computed(() => (editing ? t('ap_form_edit') : t('ap_form_title')));
</script>

<template>
    <Modal @close="emit('close')">
        <form class="mdl" @submit.prevent="submit" novalidate>
            <div class="mh"><h3>{{ title }}</h3><span class="sp"></span>
                <button class="ib" type="button" :aria-label="t('close')" @click="emit('close')"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="form">
                    <div class="fld full"><label>{{ t('ap_patient') }}</label>
                        <PatientPicker v-if="!editing" v-model="patient" />
                        <div v-else class="pickedpt"><b>{{ pn(patient) }}</b><span class="mute" dir="ltr"> · {{ patient?.code }}</span></div>
                        <div v-if="form.errors.patient_id" class="err">{{ form.errors.patient_id }}</div></div>

                    <div class="fld"><label>{{ t('ap_doctor') }}</label>
                        <select v-model="form.doctor_id" class="inp"><option v-for="d in choices" :key="d.id" :value="d.id">{{ nm(d) }}<template v-if="d.specialty"> · {{ tt(d.specialty, d.specialty_ar) }}</template></option></select>
                        <div v-if="form.errors.doctor_id" class="err">{{ form.errors.doctor_id }}</div></div>
                    <div class="fld"><label>{{ t('ap_service') }}</label>
                        <select v-model="form.service_id" class="inp"><option value="">{{ t('ap_service_none') }}</option><option v-for="s in serviceList" :key="s.id" :value="s.id">{{ nm(s) }}<template v-if="s.off"> · {{ t('sv_inactive') }}</template></option></select><FieldError of="service_id" /></div>

                    <div class="fld"><label>{{ t('ap_date') }}</label><input v-model="form.date" class="inp" type="date" dir="ltr"><div v-if="form.errors.date" class="err">{{ form.errors.date }}</div></div>
                    <div class="fld"><label>{{ t('ap_time') }}</label><input v-model="form.time" class="inp" type="time" dir="ltr"><div v-if="form.errors.time" class="err">{{ form.errors.time }}</div></div>

                    <div class="fld"><label>{{ t('ap_duration') }}</label>
                        <select v-model.number="form.duration_minutes" class="inp"><option v-for="m in durations" :key="m" :value="m">{{ m }}</option></select></div>
                    <div v-if="!branchLocked" class="fld"><label>{{ t('ap_branch') }}</label>
                        <select v-model="form.branch_id" class="inp"><option v-for="b in branchList" :key="b.id" :value="b.id">{{ nm(b) }}<template v-if="b.off"> · {{ t('inactive') }}</template></option></select><FieldError of="branch_id" /></div>

                    <div class="fld full"><label>{{ t('ap_notes') }}</label><textarea v-model="form.notes" class="inp" :placeholder="t('ap_notes_ph')"></textarea><FieldError of="notes" /></div>

                    <div class="full">
                        <label class="row small" style="gap:10px;cursor:pointer"><span class="sw" :class="{ on: form.reminder }" role="switch" :aria-checked="form.reminder" tabindex="0"
                            @click="form.reminder = !form.reminder" @keydown.space.prevent="form.reminder = !form.reminder"></span>{{ t('ap_reminder') }}</label>
                        <div class="hint" style="margin-top:4px">{{ t('ap_reminder_hint') }}</div>
                    </div>
                </div>

                <!-- the live answer -->
                <div v-if="check.ok === true && form.time" class="note ok" role="status"><Icon name="check" size="sm" /><span>{{ t('ap_free') }}</span></div>
                <div v-else-if="check.ok === false && !same" class="note" role="alert"><Icon name="alert" size="sm" /><span><template v-for="(p, k) in check.problems" :key="p.code"><span v-if="k"> </span>{{ p.message }}</template></span></div>
                <div v-else-if="checking" class="hint" style="margin-top:10px">{{ t('ap_checking') }}</div>
                <div v-if="insuranceNote" class="note info" style="margin-top:8px"><Icon name="info" size="sm" /><span>{{ t('ap_insurance_note') }}</span></div>

                <div v-if="check.slots.length" style="margin-top:12px">
                    <div class="xs mute" style="margin-bottom:6px">{{ t('ap_free_slots') }}</div>
                    <div class="chips"><button v-for="s in check.slots" :key="s" type="button" class="chip" :class="{ on: form.time === s }" dir="ltr" @click="form.time = s">{{ s }}</button></div>
                </div>
                <div v-else-if="check.ok !== null && !checking" class="hint" style="margin-top:12px">{{ t('ap_no_free') }}</div>
            </div>
            <div class="mf">
                <button class="btn line" type="button" @click="emit('close')">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="!canSave">{{ editing ? t('ap_save_btn') : t('ap_book_btn') }}</button>
            </div>
        </form>
    </Modal>
</template>
