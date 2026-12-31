<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { listChanges } from '@/lib/listChanges';

// One page for registering a patient and for editing one.
const props = defineProps({
    patient: { type: Object, default: null }, can_clinical: Boolean, insurance_on: Boolean,
    insurers: { type: Array, default: () => [] }, can_manage_insurers: { type: Boolean, default: false },
    sources: Array, blood_groups: Array, after_actions: { type: Object, default: () => ({}) },
});
const { t, pn, nm } = useT();
const editing = !!props.patient;
const p = props.patient ?? {};

const BOXES = {
    name: p.name ?? '', name_ar: p.name_ar ?? '', gender: p.gender ?? '', date_of_birth: p.date_of_birth ?? '', phone: p.phone ?? '',
    email: p.email ?? '', national_id: p.national_id ?? '', source: p.source ?? '', address: p.address ?? '',
    payer_type: p.payer_type ?? 'cash', insurer_id: p.insurer_id ?? '', member_number: p.member_number ?? '', card_expiry: p.card_expiry ?? '',
    blood_group: p.blood_group ?? '', allergies: p.allergies ?? '', no_known_allergies: p.no_known_allergies ?? false, chronic_conditions: p.chronic_conditions ?? '',
    surgeries: p.surgeries ?? '', family_history: p.family_history ?? '',
    emergency_contact: p.emergency_contact ?? '', emergency_details: p.emergency_details ?? '',
    after: 'save',
};
const form = useForm(BOXES);

// ── live duplicate check ──
const matches = ref([]);
const checked = ref(false);
let timer; let seq = 0;
const check = async () => {
    const my = ++seq;
    const params = { phone: form.phone, national_id: form.national_id, name: form.name || form.name_ar, exclude: props.patient?.id };
    if ((params.phone || '').replace(/\D/g, '').length < 7 && (params.national_id || '').length < 5 && (params.name || '').length < 4) { matches.value = []; checked.value = false; return; }
    try {
        const { data } = await window.axios.get('/patients/check-duplicate', { params });
        if (my === seq) { matches.value = data.matches; checked.value = true; }
    } catch (e) { /* the check is a help, never a blocker */ }
};
watch(() => [form.phone, form.name, form.name_ar, form.national_id], () => { clearTimeout(timer); timer = setTimeout(check, 450); });
onBeforeUnmount(() => clearTimeout(timer));
if (editing) check();

// asked and none known: a written allergy and this tick never stand together
const tickNone = () => { form.no_known_allergies = !form.no_known_allergies; if (form.no_known_allergies) form.allergies = ''; };
const writeAllergy = () => { if (form.allergies.trim()) form.no_known_allergies = false; };

// Two people may have the same file open: only the boxes changed here are written. What each held before goes with them, so a box somebody else changed too is refused once.
const FIELDS = Object.keys(BOXES).filter((k) => !['payer_type', 'insurer_id', 'member_number', 'card_expiry', 'after'].includes(k));
const rows = () => Object.fromEntries(FIELDS.map((k) => [k, form[k] ?? '']));
const list = listChanges(rows());
const edited = (d) => ({ ...d, was: Object.fromEntries(list.touched(rows()).map((k) => [k, list.accepted()[k]])) });
const seen = async (errors) => {
    await nextTick();                                                   // the page holds the file as it is now
    const clash = (errors.clash ?? '').split(',').filter(Boolean);           // what the box holds now was shown under it: the next save is made knowing it
    if (clash.length) list.saved({ ...list.accepted(), ...Object.fromEntries(clash.map((k) => [k, props.patient[k] ?? ''])) });
};

const submit = (after = 'save') => {
    form.after = after;
    if (editing) form.transform(edited).patch(`/patients/${props.patient.id}`, { preserveScroll: true, onError: seen });
    else form.post('/patients', { preserveScroll: true });
};
const insured = computed(() => form.payer_type !== 'cash');
const payers = computed(() => props.insurers.filter((i) => i.type === form.payer_type));       // insurance companies or corporate clients, never both
const choosePayer = (k) => { if (k !== form.payer_type) form.insurer_id = ''; form.payer_type = k; };
</script>

<template>
    <Head :title="editing ? t('pt_edit_title') : t('pt_new')" />
    <PageHeader :title="editing ? t('pt_edit_title') : t('pt_new')" :subtitle="editing ? t('pt_edit_sub') : t('pt_form_sub')">
        <Link :href="editing ? `/patients/${patient.id}` : '/patients'" class="btn line">{{ t('cancel') }}</Link>
    </PageHeader>

    <form class="grid g-21" @submit.prevent="submit('save')" novalidate>
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('pt_card_personal')" acc="blue">
                <div class="form">
                    <div class="fld"><label>{{ t('pt_l_name_en') }}</label><input v-model="form.name" class="inp" placeholder="e.g. Ahmed Hassan"><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('pt_l_name_ar') }}</label><input v-model="form.name_ar" class="inp" dir="rtl" placeholder="مثال: أحمد حسن"><div v-if="form.errors.name_ar" class="err">{{ form.errors.name_ar }}</div></div>
                    <div class="full hint" style="margin-top:-6px">{{ t('pt_name_hint') }}</div>
                    <div class="fld"><label>{{ t('pt_l_gender') }}</label>
                        <select v-model="form.gender" class="inp"><option value="" disabled>{{ t('lx_pick_supplier') }}</option><option value="M">{{ t('pt_male') }}</option><option value="F">{{ t('pt_female') }}</option></select>
                        <div v-if="form.errors.gender" class="err">{{ form.errors.gender }}</div></div>
                    <div class="fld"><label>{{ t('pt_l_dob') }}</label><input v-model="form.date_of_birth" class="inp" type="date" dir="ltr"><div v-if="form.errors.date_of_birth" class="err">{{ form.errors.date_of_birth }}</div></div>
                    <div class="fld"><label>{{ t('pt_l_mobile') }}</label><input v-model="form.phone" class="inp" dir="ltr" placeholder="+20 10X XXX XXXX"><div v-if="form.errors.phone" class="err">{{ form.errors.phone }}</div></div>
                    <div class="fld"><label>{{ t('pt_l_email') }}</label><input v-model="form.email" class="inp" type="email" dir="ltr"><div v-if="form.errors.email" class="err">{{ form.errors.email }}</div></div>
                    <div class="fld"><label>{{ t('pt_l_nid') }}</label><input v-model="form.national_id" class="inp" dir="ltr"><FieldError of="national_id" /></div>
                    <div class="fld"><label>{{ t('pt_l_source') }}</label>
                        <select v-model="form.source" class="inp"><option value=""></option><option v-for="s in sources" :key="s" :value="s">{{ t('pt_src_' + s) }}</option></select></div>
                    <div class="fld full"><label>{{ t('pt_l_address') }}</label><input v-model="form.address" class="inp"><FieldError of="address" /></div>
                </div>
            </Card>

            <Card v-if="insurance_on && editing" :title="t('pt_card_pays')" acc="teal">
                <div class="note info" style="margin:0"><Icon name="info" size="sm" /><span>{{ t('pt_payer_edit_note') }}</span></div>
            </Card>
            <Card v-if="insurance_on && !editing" :title="t('pt_card_pays')" acc="teal">
                <div class="seg">
                    <button v-for="k in ['cash', 'insurance', 'corporate']" :key="k" type="button" :class="{ on: form.payer_type === k }" @click="choosePayer(k)">{{ t('pt_pay_' + k) }}</button>
                </div>
                <div class="form mt">
                    <div v-if="insured && !payers.length" class="note full" role="status"><Icon name="info" size="sm" /><span>{{ t('pt_no_insurers') }} <Link v-if="can_manage_insurers" href="/insurers/create" class="b">{{ t('pt_add_insurer') }}</Link></span></div>
                    <template v-if="insured">
                        <div class="fld"><label>{{ t('pt_l_insurer') }}</label><select v-model="form.insurer_id" class="inp"><option value="">{{ t('pt_insurer_pick') }}</option><option v-for="i in payers" :key="i.id" :value="i.id">{{ nm(i) }}</option></select><div v-if="form.errors.insurer_id" class="err">{{ form.errors.insurer_id }}</div></div>
                        <div class="fld"><label>{{ t('pt_l_member') }}</label><input v-model="form.member_number" class="inp" dir="ltr"><FieldError of="member_number" /></div>
                        <div class="fld"><label>{{ t('pt_l_card_exp') }}</label><input v-model="form.card_expiry" class="inp" type="date" dir="ltr"><FieldError of="card_expiry" /></div>
                    </template>
                    <div v-else class="full mute">{{ t('pt_pays_direct') }}</div>
                </div>
            </Card>

            <Card :title="t('pt_card_medical')" acc="red">
                <div class="form">
                    <template v-if="can_clinical">
                        <div class="fld"><label>{{ t('pt_l_blood') }}</label>
                            <select v-model="form.blood_group" class="inp"><option value="">?</option><option v-for="b in blood_groups" :key="b" :value="b">{{ b + '\u200E' }}</option></select><FieldError of="blood_group" /></div>
                        <div class="fld"><label>{{ t('pt_l_allergies') }}</label><input v-model="form.allergies" class="inp" :placeholder="t('pt_ph_allergy')" @input="writeAllergy"><FieldError of="allergies" />
                            <label class="row small" style="gap:10px;cursor:pointer;margin-top:8px" data-no-allergy><span class="cb" :class="{ on: form.no_known_allergies }" role="checkbox" :aria-checked="!!form.no_known_allergies" :aria-label="t('pt_l_no_allergy')" tabindex="0" @click="tickNone" @keydown.space.prevent="tickNone"></span>{{ t('pt_l_no_allergy') }}</label></div>
                        <div class="fld full"><label>{{ t('pt_l_chronic') }}</label><input v-model="form.chronic_conditions" class="inp"><FieldError of="chronic_conditions" /></div>
                        <div class="fld full"><label>{{ t('pt_l_surgeries') }}</label><input v-model="form.surgeries" class="inp"><FieldError of="surgeries" /></div>
                        <div class="fld full"><label>{{ t('pt_l_family') }}</label><input v-model="form.family_history" class="inp"><FieldError of="family_history" /></div>
                    </template>
                    <div class="fld"><label>{{ t('pt_l_emerg') }}</label><input v-model="form.emergency_contact" class="inp"><FieldError of="emergency_contact" /></div>
                    <div class="fld"><label>{{ t('pt_l_emerg2') }}</label><input v-model="form.emergency_details" class="inp" dir="ltr"><FieldError of="emergency_details" /></div>
                </div>
                <div v-if="!can_clinical" class="hint" style="margin-top:10px">{{ t('pt_clinical_locked') }}</div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('pt_card_dup')" acc="amber">
                <template v-if="matches.length">
                    <div v-for="m in matches" :key="m.id" style="margin-bottom:12px">
                        <div class="note"><Icon name="alert" size="sm" />
                            <div><b>{{ t('pt_dup_possible') }}</b><br>{{ pn(m) }} · <span dir="ltr">{{ m.phone }}</span><br>
                                <span class="small">{{ t('pt_dup_' + m.reason) }}</span></div></div>
                        <Link :href="m.url" class="btn line" style="width:100%">{{ t('pt_dup_open') }}</Link>
                    </div>
                </template>
                <div v-else-if="checked" class="small mute">{{ t('pt_dup_none') }}</div>
                <div v-else class="small mute">{{ t('pt_dup_wait') }}</div>
            </Card>

            <Card :title="t('pt_card_next')">
                <div class="col">
                    <button class="btn" type="submit" :disabled="form.processing"><Icon name="check" size="sm" />{{ editing ? t('save_changes') : t('pt_save') }}</button>
                    <template v-if="!editing">
                        <button v-if="after_actions.book" class="btn line" type="button" :disabled="form.processing" @click="submit('book')">{{ t('pt_save_book') }}</button>
                        <button v-if="after_actions.checkin" class="btn line" type="button" :disabled="form.processing" @click="submit('checkin')">{{ t('pt_save_checkin') }}</button>
                    </template>
                </div>
            </Card>
        </div>
    </form>
</template>
