<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// One page for "add a user" and "edit a user": the person, their role, and the screens THEY may open.
import { percentOf } from '@/lib/format';
const props = defineProps({
    user: Object, roles: Array, branch_list: Array, groups: Array, role_defaults: Object, limit: Object, needs_password: Boolean,
    default_language: { type: String, default: 'en' },
    can_see_patients_roles: { type: Array, default: () => ['owner', 'branch_manager'] },
    doctor: { type: Object, default: null }, leaves: { type: Array, default: () => [] }, slot_choices: { type: Array, default: () => [10, 15, 20, 30, 45, 60] },
});
const { t, tt, nm, label, isAr } = useT();

const editing = !!props.user;
const OWNER = 'owner';

// Screens whose module this organization has switched on (the only ones that can be ticked).
const enabled = new Set(props.groups.flatMap((g) => g.items).filter((i) => !i.off).map((i) => i.id));
const startingSet = (role) => (props.role_defaults[role] ?? []).filter((id) => enabled.has(id));

const form = useForm({
    name: props.user?.name ?? '',
    email: props.user?.email ?? '',
    phone: props.user?.phone ?? '',
    language: props.user?.language ?? props.default_language,
    role: props.user?.role ?? 'receptionist',
    sees_patients: props.user?.sees_patients ?? false,
    branch_id: props.user?.branch_id ?? null,
    permissions: props.user ? (props.user.permissions ?? []).filter((id) => enabled.has(id)) : startingSet('receptionist'),
    password: '',
    password_confirmation: '',
    // The calendar settings, used only while the role is Doctor.
    doctor: props.doctor ? JSON.parse(JSON.stringify(props.doctor)) : null,
});

const isOwnerRole = computed(() => form.role === OWNER);
const canSeePatients = computed(() => props.can_see_patients_roles.includes(form.role));
const isDoctor = computed(() => form.role === 'doctor' || (canSeePatients.value && form.sees_patients));

// ── doctor schedule ──
const WEEK_ORDER = [6, 0, 1, 2, 3, 4, 5];   // the working week starts on Saturday
const COLORS = ['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8'];
const dayName = (d) => new Intl.DateTimeFormat(isAr() ? 'ar-EG' : 'en-US', { weekday: 'long' }).format(new Date(2024, 0, 7 + d));   // 7 Jan 2024 is a Sunday
const mins = (v) => { const [h, m] = String(v || '0:0').split(':').map(Number); return h * 60 + (m || 0); };
// How many bookable slots a day has: the same rule the server uses (a slot must fit completely inside a working stretch).
const slotCount = (day, step) => {
    if (!day.on || !day.from || !day.to) return 0;
    const from = mins(day.from), to = mins(day.to);
    if (to <= from) return 0;
    const spans = day.break_from && day.break_to ? [[from, Math.min(mins(day.break_from), to)], [Math.max(mins(day.break_to), from), to]] : [[from, to]];
    return spans.reduce((n, [a, b]) => n + (b > a ? Math.floor((b - a) / step) : 0), 0);
};
const weekSlots = computed(() => (form.doctor ? form.doctor.schedule.reduce((n, d) => n + slotCount(d, Number(form.doctor.slot_minutes)), 0) : 0));
const dayError = (i) => form.errors[`doctor.schedule.${i}.to`];

// ── leave (only for a doctor that is already saved) ──
const lf = useForm({ starts_on: '', ends_on: '', reason: '' });
const canAddLeave = computed(() => !!props.user && (props.user.role === 'doctor' || props.user.sees_patients));
const addLeave = () => lf.post(`/users/${props.user.id}/leaves`, { preserveScroll: true, onSuccess: () => lf.reset() });
const removeLeave = (l) => router.delete(`/users/${props.user.id}/leaves/${l.id}`, { preserveScroll: true });
const roleLabel = computed(() => { const r = props.roles.find((x) => x.value === form.role); return r ? label(r) : form.role; });

// Choosing a role puts its starting set of screens in place; the admin then adjusts it for this person.
const pickRole = (role) => {
    if (props.user?.is_me || role === form.role) return;
    form.role = role;
    form.permissions = startingSet(role);
};
const resetToRole = () => { form.permissions = startingSet(form.role); };

const has = (id) => form.permissions.includes(id);
const flip = (item) => {
    if (item.off) return;
    form.permissions = has(item.id) ? form.permissions.filter((x) => x !== item.id) : [...form.permissions, item.id];
};
const groupIds = (g) => g.items.filter((i) => !i.off).map((i) => i.id);
const groupCount = (g) => groupIds(g).filter(has).length;
const setGroup = (g, on) => {
    const ids = groupIds(g);
    form.permissions = on ? [...new Set([...form.permissions, ...ids])] : form.permissions.filter((x) => !ids.includes(x));
};
const total = computed(() => enabled.size);

const pct = computed(() => percentOf(props.limit.used, props.limit.max));
const full = computed(() => !editing && props.limit.max !== null && props.limit.used >= props.limit.max);

const submit = () => {
    if (editing) form.patch(`/users/${props.user.id}`, { preserveScroll: true });
    else form.post('/users', { preserveScroll: true });
};
</script>

<template>
    <Head :title="editing ? t('edit_user') : t('add_user')" />
    <PageHeader :title="editing ? t('edit_user') : t('add_user')" :subtitle="t('add_user_sub')">
        <Link href="/users" class="btn line">{{ t('back_to_users') }}</Link>
    </PageHeader>

    <div v-if="full" class="note" role="alert"><Icon name="alert" size="sm" /><span>{{ t('limit_reached_note') }}</span></div>

    <form class="split" @submit.prevent="submit" novalidate>
        <div class="col" style="gap:18px;min-width:0">

            <!-- The person -->
            <Card :title="t('user_details')" :sub="t('user_details_sub')" acc="blue">
                <div class="form">
                    <div class="fld"><label>{{ t('full_name') }}</label><input v-model="form.name" class="inp" required><div v-if="form.errors.name" class="err">{{ form.errors.name }}</div></div>
                    <div class="fld"><label>{{ t('email') }}</label>
                        <input v-model="form.email" class="inp" type="email" dir="ltr" :disabled="editing" required>
                        <div v-if="form.errors.email" class="err">{{ form.errors.email }}</div></div>
                    <div class="fld"><label>{{ t('phone') }}</label><input v-model="form.phone" class="inp" dir="ltr"><FieldError of="phone" /></div>
                    <div class="fld"><label>{{ t('language') }}</label>
                        <select v-model="form.language" class="inp"><option value="en">English</option><option value="ar">العربية</option></select></div>
                    <div class="fld"><label>{{ t('branch_col') }}</label>
                        <select v-model="form.branch_id" class="inp"><option :value="null">{{ t('all_branches') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}<template v-if="b.is_active === false"> · {{ t('inactive') }}</template></option></select>
                        <div class="hint">{{ t('branch_pin_hint') }}</div>
                        <div v-if="form.errors.branch_id" class="err">{{ form.errors.branch_id }}</div></div>
                </div>

                <template v-if="needs_password">
                    <div class="form" style="margin-top:14px">
                        <div class="fld"><label>{{ editing ? t('new_password_optional') : t('password') }}</label>
                            <input v-model="form.password" class="inp" type="password" dir="ltr" autocomplete="new-password" :required="!editing">
                            <div v-if="form.errors.password" class="err">{{ form.errors.password }}</div></div>
                        <div class="fld"><label>{{ t('confirm_password') }}</label>
                            <input v-model="form.password_confirmation" class="inp" type="password" dir="ltr" autocomplete="new-password" :required="!editing"></div>
                    </div>
                    <div v-if="!editing" class="hint" style="margin-top:8px">{{ t('password_note_on') }}</div>
                </template>
                <div v-else-if="!editing" class="note info" style="margin:14px 0 0"><Icon name="info" size="sm" /><span>{{ t('password_note_invite') }}</span></div>
            </Card>

            <!-- Their role -->
            <Card :title="t('role_title')" :sub="t('role_title_sub')" acc="violet">
                <div class="rolegrid" role="radiogroup" :aria-label="t('role')">
                    <button v-for="r in roles" :key="r.value" type="button" class="rolepick" :class="{ on: form.role === r.value }"
                            role="radio" :aria-checked="form.role === r.value" :disabled="user?.is_me && form.role !== r.value" @click="pickRole(r.value)">
                        <b>{{ label(r) }}</b>
                        <span>{{ r.value === OWNER ? t('full_access') : t('screens_count', { n: startingSet(r.value).length }) }}</span>
                    </button>
                </div>
                <div v-if="form.errors.role" class="err">{{ form.errors.role }}</div>
                <div v-if="canSeePatients" class="mt">
                    <label class="row small" style="gap:10px;cursor:pointer"><span class="sw" :class="{ on: form.sees_patients }" role="switch" :aria-checked="form.sees_patients" tabindex="0"
                        @click="form.sees_patients = !form.sees_patients" @keydown.space.prevent="form.sees_patients = !form.sees_patients"></span><b>{{ t('us_sees_patients') }}</b></label>
                    <div class="hint" style="margin-top:4px">{{ t('us_sees_patients_hint') }}</div>
                </div>
            </Card>

            <!-- When this doctor can be booked -->
            <Card v-if="isDoctor && form.doctor" :title="t('ds_card')" :sub="t('ds_card_sub')" acc="blue">
                <div class="form">
                    <div class="fld"><label>{{ t('ds_specialty') }}</label><input v-model="form.doctor.specialty" class="inp"><FieldError of="doctor.specialty" /></div>
                    <div class="fld"><label>{{ t('ds_specialty_ar') }}</label><input v-model="form.doctor.specialty_ar" class="inp" dir="rtl"><FieldError of="doctor.specialty_ar" /></div>
                    <div class="fld"><label>{{ t('ds_slot') }}</label>
                        <select v-model="form.doctor.slot_minutes" class="inp"><option v-for="m in slot_choices" :key="m" :value="m">{{ t('ds_slot_min', { n: m }) }}</option></select></div>
                    <div class="fld"><label>{{ t('ds_color') }}</label>
                        <div class="swatches"><button v-for="c in COLORS" :key="c" type="button" class="swatch" :class="{ on: form.doctor.color === c }" :style="{ background: `var(--${c})` }"
                            role="radio" :aria-checked="form.doctor.color === c" :aria-label="c" @click="form.doctor.color = c"></button></div></div>
                </div>

                <div class="sched mt">
                    <div v-for="d in WEEK_ORDER" :key="d" class="sched-row" :class="{ off: !form.doctor.schedule[d].on }">
                        <div class="sched-head">
                            <button type="button" class="sw" :class="{ on: form.doctor.schedule[d].on }" role="switch" :aria-checked="form.doctor.schedule[d].on" :aria-label="dayName(d)" @click="form.doctor.schedule[d].on = !form.doctor.schedule[d].on"></button>
                            <span class="dayname">{{ dayName(d) }}</span>
                            <span class="sp"></span>
                            <span v-if="form.doctor.schedule[d].on" class="cnt" dir="ltr">{{ t('ds_slots', { n: slotCount(form.doctor.schedule[d], Number(form.doctor.slot_minutes)) }) }}</span>
                            <span v-else class="mute small">{{ t('ds_off') }}</span>
                        </div>
                        <div v-if="form.doctor.schedule[d].on" class="sched-times">
                            <label class="tf"><span>{{ t('ds_from') }}</span><input v-model="form.doctor.schedule[d].from" class="inp" type="time" dir="ltr"></label>
                            <label class="tf"><span>{{ t('ds_to') }}</span><input v-model="form.doctor.schedule[d].to" class="inp" type="time" dir="ltr"></label>
                            <label class="tf"><span>{{ t('ds_break_from') }}</span><input v-model="form.doctor.schedule[d].break_from" class="inp" type="time" dir="ltr"></label>
                            <label class="tf"><span>{{ t('ds_break_to') }}</span><input v-model="form.doctor.schedule[d].break_to" class="inp" type="time" dir="ltr"></label>
                        </div>
                        <div v-if="dayError(d)" class="err" style="margin-top:6px">{{ dayError(d) }}</div>
                    </div>
                </div>
                <div class="hint" style="margin-top:10px" dir="ltr">{{ t('ds_week_total', { n: weekSlots }) }}</div>
            </Card>

            <Card v-if="isDoctor" :title="t('ds_leave_card')" :sub="t('ds_leave_sub')" acc="amber">
                <template v-if="canAddLeave">
                    <div v-for="l in leaves" :key="l.id" class="row" style="padding:8px 0;border-top:1px solid var(--line)">
                        <div style="flex:1"><span dir="ltr">{{ l.starts_on }} → {{ l.ends_on }}</span><span v-if="l.reason" class="mute"> · {{ l.reason }}</span> <span v-if="l.booked" class="bd warn nodot" data-booked>{{ t('ds_leave_booked_row', { n: l.booked }) }}</span></div>
                        <button type="button" class="btn ghost xs" @click="removeLeave(l)"><Icon name="trash" size="sm" />{{ t('ds_leave_remove') }}</button>
                    </div>
                    <div v-if="!leaves.length" class="small mute" style="margin-bottom:12px">{{ t('ds_leave_none') }}</div>
                    <div class="form" style="margin-top:12px">
                        <div class="fld"><label>{{ t('ds_leave_from') }}</label><input v-model="lf.starts_on" class="inp" type="date" dir="ltr"><div v-if="lf.errors.starts_on" class="err">{{ lf.errors.starts_on }}</div></div>
                        <div class="fld"><label>{{ t('ds_leave_to') }}</label><input v-model="lf.ends_on" class="inp" type="date" dir="ltr"><div v-if="lf.errors.ends_on" class="err">{{ lf.errors.ends_on }}</div></div>
                        <div class="fld full"><label>{{ t('ds_leave_reason') }}</label><input v-model="lf.reason" class="inp"></div>
                    </div>
                    <button type="button" class="btn line" style="margin-top:12px" :disabled="lf.processing" @click="addLeave"><Icon name="plus" size="sm" />{{ t('ds_leave_add') }}</button>
                </template>
                <div v-else class="small mute">{{ t('ds_leave_after_save') }}</div>
            </Card>

            <!-- What this person may open -->
            <Card :title="t('access_title')" :sub="t('access_sub')" acc="teal">
                <div v-if="isOwnerRole" class="note ok" style="margin:0"><Icon name="check" size="sm" /><span>{{ t('admin_full_access') }}</span></div>
                <template v-else>
                    <div class="row wrap" style="margin-bottom:14px">
                        <span class="bd info nodot">{{ t('screens_ticked', { n: form.permissions.length, m: total }) }}</span>
                        <span class="sp"></span>
                        <button class="btn ghost sm" type="button" @click="resetToRole">{{ t('reset_to_role') }}</button>
                    </div>
                    <div v-if="form.errors.permissions" class="err" style="margin-bottom:10px">{{ form.errors.permissions }}</div>

                    <section v-for="g in groups" :key="g.en" class="permgrp">
                        <header>
                            <h4>{{ tt(g.en, g.ar) }}</h4>
                            <span class="xs mute">{{ groupCount(g) }} / {{ groupIds(g).length }}</span>
                            <span class="sp"></span>
                            <button v-if="groupIds(g).length" class="btn ghost xs" type="button" @click="setGroup(g, true)">{{ t('select_all') }}</button>
                            <button v-if="groupIds(g).length" class="btn ghost xs" type="button" @click="setGroup(g, false)">{{ t('clear_all') }}</button>
                        </header>
                        <div class="permgrid">
                            <button v-for="i in g.items" :key="i.id" type="button" class="permitem" :class="{ on: has(i.id), off: i.off }"
                                    role="checkbox" :aria-checked="has(i.id)" :disabled="i.off" @click="flip(i)">
                                <span class="cb" :class="{ on: has(i.id) }"></span>
                                <Icon :name="i.icon" size="sm" />
                                <span class="nm">{{ tt(i.en, i.ar) }}</span>
                                <span v-if="i.off" class="bd mute nodot">{{ t('module_off') }}</span>
                            </button>
                        </div>
                    </section>
                </template>
            </Card>
        </div>

        <aside class="sticky">
            <Card :title="t('users_summary')" acc="green">
                <div class="sumline">
                    <div class="sumname">{{ form.name || t('add_user') }}</div>
                    <div class="xs mute">{{ roleLabel }}</div>
                </div>
                <dl class="kv">
                    <dt>{{ t('role') }}</dt><dd>{{ roleLabel }}</dd>
                    <dt>{{ t('access') }}</dt><dd>{{ isOwnerRole ? t('full_access') : t('screens_ticked', { n: form.permissions.length, m: total }) }}</dd>
                </dl>
                <div v-if="limit.max !== null" style="margin-top:16px">
                    <div class="xs mute">{{ t('users_in_use', { used: limit.used, max: limit.max }) }}</div>
                    <div class="pbar org-use wide"><i :style="{ width: pct + '%' }" :class="{ hot: pct >= 90 }"></i></div>
                </div>
                <button class="btn" type="submit" style="width:100%;margin-top:18px" :disabled="form.processing || full"><Icon name="check" size="sm" />{{ t('save_user') }}</button>
                <Link href="/users" class="btn line" style="width:100%;margin-top:8px">{{ t('cancel') }}</Link>
            </Card>
        </aside>
    </form>
</template>
