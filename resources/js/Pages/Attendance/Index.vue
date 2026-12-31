<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';

// Attendance and leave: a month where everyone is present unless marked, leave requests, and the clinic's days off.
const props = defineProps({
    month: String, prev: String, next: String, days: Array, rows: Array, leaves: Array, people: Array, leave_types: Array, rules: Object, today: String, tab: String,
    can_mark: Boolean, can_decide: Boolean, can_rules: Boolean,
});
const { t, nm, pn, isAr } = useT();

const [cur, openTab] = useTab(['grid', 'leave', 'rules'], props.tab);
const DOW = [6, 0, 1, 2, 3, 4, 5];                                   // the week as the clinic writes it: Saturday first

// ── the month ───────────────────────────────────────────────────────
const CLASS = { present: 'ok', absent: 'bad', leave: 'warn', off: 'mute' };
const letter = (s) => (CLASS[s] ? t('at_c_' + s) : '');
const editing = ref(null);                                           // { row, date, cell, form }
const open = (row, i) => {
    const cell = row.cells[i]; const date = props.days[i].date;
    if (!props.can_mark || ['none', 'future'].includes(cell.s)) return;
    const m = row.marks[date] ?? {};
    editing.value = { row, date, cell, form: { status: m.status === 'absent' ? 'absent' : 'present', late_minutes: m.late ?? 0, overtime_hours: m.overtime ?? 0, note: m.note ?? '' } };
};
const workingDay = computed(() => editing.value && ['present', 'absent'].includes(editing.value.cell.s));
const save = () => {
    const e = editing.value;
    router.put('/attendance/mark', {
        employee_id: e.row.id, date: e.date, status: workingDay.value ? e.form.status : 'present',
        late_minutes: e.form.status === 'absent' || !workingDay.value ? 0 : Number(e.form.late_minutes) || 0, overtime_hours: e.form.status === 'absent' ? 0 : Number(e.form.overtime_hours) || 0, note: e.form.note || null,
    }, { preserveScroll: true, onSuccess: () => { editing.value = null; } });
};
const clear = () => {
    const e = editing.value;
    router.put('/attendance/mark', { employee_id: e.row.id, date: e.date, status: 'present', late_minutes: 0, overtime_hours: 0, note: null }, { preserveScroll: true, onSuccess: () => { editing.value = null; } });
};
watch(() => props.month, () => { editing.value = null; });          // another month: the open day is not on it
const mark = (cell) => (cell.l || cell.o ? ' •' : '');

// ── leave ───────────────────────────────────────────────────────────
const req = reactive({ employee_id: '', type: props.leave_types[0], starts_on: props.today, ends_on: props.today, reason: '', approve_now: false });
const picked = computed(() => props.people.find((p) => p.id === Number(req.employee_id)));
const sendLeave = () => router.post('/leave', { employee_id: Number(req.employee_id), type: req.type, starts_on: req.starts_on, ends_on: req.ends_on, reason: req.reason || null, approve_now: req.approve_now }, { preserveScroll: true });
const approve = (l) => router.post(`/leave/${l.id}/approve`, {}, { preserveScroll: true });
const declining = ref(null);
const declineNote = ref('');
const askDecline = (l) => { declining.value = declining.value === l.id ? null : l.id; declineNote.value = ''; };
const decline = (l) => router.post(`/leave/${l.id}/decline`, { note: declineNote.value.trim() || null }, { preserveScroll: true, onSuccess: () => { declining.value = null; declineNote.value = ''; } });
const cancelLeave = (l) => router.post(`/leave/${l.id}/cancel`, {}, { preserveScroll: true });
const pending = computed(() => props.leaves.filter((l) => l.status === 'pending').length);

// ── the clinic's days off ───────────────────────────────────────────
const rules = reactive({ weekly_off: [...props.rules.weekly_off], holidays: props.rules.holidays.map((h) => ({ ...h })), annual_days: props.rules.annual_days, casual_days: props.rules.casual_days });
const toggleOff = (d) => { const i = rules.weekly_off.indexOf(d); i < 0 ? rules.weekly_off.push(d) : rules.weekly_off.splice(i, 1); };
const addHoliday = () => rules.holidays.push({ date: props.today, name: '' });
const dropHoliday = (i) => rules.holidays.splice(i, 1);
const saveRules = () => router.put('/attendance/rules', {
    weekly_off: [...rules.weekly_off], holidays: rules.holidays.filter((h) => h.date || h.name.trim()).map((h) => ({ date: h.date || null, name: h.name.trim() || null })),
    annual_days: rules.annual_days === '' ? null : Number(rules.annual_days), casual_days: rules.casual_days === '' ? null : Number(rules.casual_days),
}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('at_title')" />
    <PageHeader :title="t('at_title')" :subtitle="t('at_sub')" />

    <div class="tabs">
        <button type="button" :class="{ on: cur === 'grid' }" data-tab="grid" @click="openTab('grid')">{{ t('at_tab_grid') }}</button>
        <button type="button" :class="{ on: cur === 'leave' }" data-tab="leave" @click="openTab('leave')">{{ t('at_tab_leave') }}<span v-if="pending" class="cnt hot" style="margin-inline-start:6px">{{ pending }}</span></button>
        <button type="button" :class="{ on: cur === 'rules' }" data-tab="rules" @click="openTab('rules')">{{ t('at_tab_rules') }}</button>
    </div>

    <!-- the month -->
    <template v-if="cur === 'grid'">
        <div class="row" style="gap:10px;margin-bottom:12px">
            <Link :href="`/attendance?month=${prev}`" class="btn line sm" preserve-scroll preserve-state data-act="prev"><Icon name="chevd" size="sm" />{{ t('at_prev') }}</Link>
            <b dir="ltr" data-month>{{ month }}</b>
            <Link :href="`/attendance?month=${next}`" class="btn line sm" preserve-scroll preserve-state data-act="next">{{ t('at_next') }}</Link>
            <span class="sp"></span>
            <div class="legend"><span><i style="background:var(--green)"></i>{{ t('at_present') }}</span><span><i style="background:var(--red)"></i>{{ t('at_absent') }}</span><span><i style="background:var(--amber)"></i>{{ t('at_leave') }}</span><span><i style="background:var(--line2)"></i>{{ t('at_off') }}</span></div>
        </div>
        <div v-if="can_mark" class="hint" style="margin-bottom:8px">{{ t('at_tip') }}</div>

        <div v-if="editing" class="card" style="margin-bottom:16px;--acc:var(--blue)" data-editor>
            <div class="ch"><h3>{{ t('at_edit_title', { name: pn(editing.row), date: editing.date }) }}</h3></div>
            <div class="form">
                <div v-if="workingDay" class="fld"><label>{{ t('at_edit_status') }}</label>
                    <select v-model="editing.form.status" class="inp" name="status"><option value="present">{{ t('at_present') }}</option><option value="absent">{{ t('at_absent') }}</option></select><FieldError of="status" /></div>
                <div v-if="workingDay && editing.form.status === 'present'" class="fld"><label>{{ t('at_edit_late') }}</label><input v-model="editing.form.late_minutes" class="inp" name="late_minutes" type="number" min="0" max="480" dir="ltr"><FieldError of="late_minutes" /></div>
                <div v-if="editing.form.status === 'present'" class="fld"><label>{{ t('at_edit_ot') }}</label><input v-model="editing.form.overtime_hours" class="inp" name="overtime_hours" type="number" min="0" max="16" step="0.5" dir="ltr"><FieldError of="overtime_hours" /></div>
                <div class="fld"><label>{{ t('at_edit_note') }}</label><input v-model="editing.form.note" class="inp" name="note"><FieldError of="note" /></div>
            </div>
            <div class="row" style="gap:8px;margin-top:10px">
                <button type="button" class="btn" data-act="save" @click="save">{{ t('at_edit_save') }}</button>
                <button type="button" class="btn line" data-act="clear" @click="clear">{{ t('at_edit_clear') }}</button>
                <button type="button" class="btn ghost" data-act="close" @click="editing = null">{{ t('at_edit_close') }}</button>
            </div>
        </div>

        <div class="tw">
            <table class="tbl dense" style="font-size:11.5px">
                <thead><tr>
                    <th>{{ t('at_col_employee') }}</th>
                    <th v-for="d in days" :key="d.date" class="num" style="padding:8px 3px;text-align:center" :style="d.off ? 'color:var(--faint)' : ''">{{ d.day }}</th>
                    <th class="num">{{ t('at_col_absent') }}</th><th class="num">{{ t('at_col_late') }}</th><th class="num">{{ t('at_col_ot') }}</th>
                </tr></thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.id" data-row>
                        <td style="white-space:nowrap"><span class="b">{{ pn(r) }}</span> <span class="xs mute" dir="ltr">{{ r.code }}</span></td>
                        <td v-for="(c, i) in r.cells" :key="i" style="padding:3px">
                            <button type="button" class="cellbtn" :data-cell="`${r.id}|${days[i].date}`" :data-status="c.s" :disabled="!can_mark || c.s === 'none' || c.s === 'future'"
                                :class="CLASS[c.s] ? 'bd ' + CLASS[c.s] + ' nodot' : ''" style="min-width:22px;height:24px;border-radius:6px;text-align:center;font-weight:700;padding:0 2px" @click="open(r, i)">{{ letter(c.s) }}{{ mark(c) }}</button>
                        </td>
                        <td class="num" dir="ltr">{{ r.totals.absent }}</td><td class="num" dir="ltr">{{ r.totals.late_minutes }}</td><td class="num" dir="ltr">{{ r.totals.overtime_hours }}</td>
                    </tr>
                    <tr v-if="!rows.length"><td :colspan="days.length + 4" class="mute" style="text-align:center;padding:28px">{{ t('at_none') }}</td></tr>
                </tbody>
            </table>
        </div>
    </template>

    <!-- leave requests -->
    <template v-else-if="cur === 'leave'">
        <Card v-if="can_decide" :title="t('lv_new')" acc="blue" style="margin-bottom:16px" data-card="new-leave">
            <div class="form">
                <div class="fld"><label>{{ t('lv_employee') }}</label>
                    <select v-model="req.employee_id" class="inp" name="employee_id"><option value="">{{ t('lv_pick') }}</option><option v-for="p in people" :key="p.id" :value="p.id">{{ pn(p) }} · {{ p.code }}</option></select><FieldError of="employee_id" /></div>
                <div class="fld"><label>{{ t('lv_type') }}</label>
                    <select v-model="req.type" class="inp" name="type"><option v-for="k in leave_types" :key="k" :value="k">{{ t('lv_t_' + k) }}</option></select><FieldError of="type" /></div>
                <div class="fld"><label>{{ t('lv_from') }}</label><input v-model="req.starts_on" class="inp" name="starts_on" type="date" dir="ltr"><FieldError of="starts_on" /></div>
                <div class="fld"><label>{{ t('lv_to') }}</label><input v-model="req.ends_on" class="inp" name="ends_on" type="date" dir="ltr"><FieldError of="ends_on" /></div>
                <div class="fld" style="grid-column:1/-1"><label>{{ t('lv_reason') }}</label><input v-model="req.reason" class="inp" name="reason"><FieldError of="reason" /></div>
            </div>
            <div v-if="picked" class="hint" style="margin-top:8px" data-balance>{{ t('lv_balance', { a: picked.balances.annual.left, c: picked.balances.casual.left }) }}</div>
            <label class="row" style="gap:8px;margin-top:10px"><input v-model="req.approve_now" type="checkbox" name="approve_now"> {{ t('lv_approve_now') }}</label>
            <button type="button" class="btn" style="margin-top:10px" data-act="send-leave" :disabled="!req.employee_id" @click="sendLeave"><Icon name="check" size="sm" />{{ t('lv_send') }}</button>
        </Card>

        <div class="tw">
            <table class="tbl">
                <tbody>
                    <template v-for="l in leaves" :key="l.id">
                    <tr data-leave>
                        <td><span class="b">{{ pn(l.employee) }}</span> <span class="xs mute" dir="ltr">{{ l.employee.code }}</span><div class="xs mute">{{ l.reason }}</div></td>
                        <td>{{ t('lv_t_' + l.type) }}</td>
                        <td dir="ltr">{{ l.starts_on }} → {{ l.ends_on }}<div class="xs mute">{{ t('lv_days', { n: l.days }) }}</div></td>
                        <td><span class="bd nodot" :class="{ ok: l.status === 'approved', warn: l.status === 'pending', mute: l.status !== 'approved' && l.status !== 'pending' }">{{ t('lv_status_' + l.status) }}</span><div v-if="l.decision_note" class="xs mute">{{ l.decision_note }}</div></td>
                        <td class="num" style="white-space:nowrap">
                            <template v-if="can_decide">
                                <button v-if="l.status === 'pending'" type="button" class="btn soft xs" data-act="approve" @click="approve(l)">{{ t('lv_approve') }}</button>
                                <button v-if="l.status === 'pending'" type="button" class="btn ghost xs" data-act="decline" @click="askDecline(l)">{{ t('lv_decline') }}</button>
                                <button v-if="l.status === 'pending' || (l.status === 'approved' && l.ends_on >= today)" type="button" class="btn ghost xs" data-act="cancel" @click="cancelLeave(l)">{{ t('lv_cancel') }}</button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="declining === l.id && l.status === 'pending'" data-decline-form><td colspan="5"><div class="row" style="gap:8px"><input v-model="declineNote" class="inp" name="note" maxlength="255" :placeholder="t('lv_decline_note')" :aria-label="t('lv_decline_note')">
                        <button type="button" class="btn sm" data-act="decline-confirm" @click="decline(l)">{{ t('lv_decline_confirm') }}</button></div><FieldError of="note" /></td></tr>
                    </template>
                    <tr v-if="!leaves.length"><td class="mute" style="text-align:center;padding:28px">{{ t('lv_none') }}</td></tr>
                </tbody>
            </table>
        </div>
    </template>

    <!-- the clinic's days off -->
    <Card v-else :title="t('at_rules_title')" acc="violet" data-card="rules">
        <div class="hint" style="margin-bottom:12px">{{ t('at_rules_hint') }}</div>
        <div class="form" style="grid-template-columns:1fr">
            <div class="fld"><label>{{ t('at_rules_off') }}</label>
                <div class="chips"><button v-for="d in DOW" :key="d" type="button" class="chip" :class="{ on: rules.weekly_off.includes(d) }" :data-dow="d" :disabled="!can_rules" @click="toggleOff(d)">{{ t('at_dow_' + d) }}</button></div><FieldError of="weekly_off" /></div>
            <div class="fld"><label>{{ t('at_rules_annual') }}</label><input v-model="rules.annual_days" class="inp" name="annual_days" type="number" min="0" max="60" dir="ltr" :disabled="!can_rules" style="max-width:140px"><FieldError of="annual_days" /></div>
            <div class="fld"><label>{{ t('at_rules_casual') }}</label><input v-model="rules.casual_days" class="inp" name="casual_days" type="number" min="0" max="30" dir="ltr" :disabled="!can_rules" style="max-width:140px"><FieldError of="casual_days" /></div>
            <div class="fld"><label>{{ t('at_rules_holidays') }}</label>
                <div v-for="(h, i) in rules.holidays" :key="i" class="row" data-holiday style="gap:8px;margin-bottom:6px">
                    <input v-model="h.date" class="inp" name="holiday_date" type="date" dir="ltr" :disabled="!can_rules" style="max-width:170px">
                    <input v-model="h.name" class="inp" name="holiday_name" :placeholder="t('at_rules_holiday_name')" :aria-label="t('at_rules_holiday_name')" :disabled="!can_rules">
                    <button v-if="can_rules" type="button" class="btn ghost xs" data-act="drop-holiday" @click="dropHoliday(i)">{{ t('at_rules_holiday_remove') }}</button>
                </div>
                <button v-if="can_rules" type="button" class="btn line sm" data-act="add-holiday" style="align-self:flex-start" @click="addHoliday"><Icon name="plus" size="sm" />{{ t('at_rules_holiday_add') }}</button><FieldError of="holidays" /></div>
            <button v-if="can_rules" type="button" class="btn" data-act="save-rules" @click="saveRules"><Icon name="check" size="sm" />{{ t('at_rules_save') }}</button>
        </div>
    </Card>
</template>
