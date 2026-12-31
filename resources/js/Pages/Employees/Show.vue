<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// One member of staff: the file, leave left, this month, documents.
const props = defineProps({ e: Object, documents: Array, doc_types: Array, balances: Object, leaves: Array, attendance: Object, currency: String, today: String, can_edit: Boolean, can_salary: Boolean });
const { t, nm, pn } = useT();

const left = computed(() => props.e.status === 'left');

const ending = ref(false);
const end = reactive({ end_date: props.today, end_reason: '' });
const submitEnd = () => router.post(`/employees/${props.e.id}/end`, { end_date: end.end_date, end_reason: end.end_reason || null }, { preserveScroll: true, onSuccess: () => { ending.value = false; end.end_reason = ''; } });
const returning = ref(false);
const backOn = ref(props.today);
const dayAfter = (d) => { const x = new Date(`${d}T00:00:00Z`); x.setUTCDate(x.getUTCDate() + 1); return x.toISOString().slice(0, 10); };
const rejoin = () => router.post(`/employees/${props.e.id}/reactivate`, { back_on: backOn.value }, { preserveScroll: true, onSuccess: () => { returning.value = false; } });

const doc = reactive({ type: 'contract', name: '', expires_on: '', file: null });
const fileBox = ref(null);
const chooseFile = (ev) => { doc.file = ev.target.files?.[0] ?? null; };
const upload = () => {
    if (!doc.file) return;
    router.post(`/employees/${props.e.id}/documents`, { file: doc.file, type: doc.type, name: doc.name || null, expires_on: doc.expires_on || null }, {
        forceFormData: true, preserveScroll: true, onSuccess: () => { Object.assign(doc, { type: 'contract', name: '', expires_on: '', file: null }); if (fileBox.value) fileBox.value.value = ''; },
    });
};
const dropDoc = (d) => window.confirm(t('pt_doc_confirm', { name: d.name })) && router.delete(`/employees/${props.e.id}/documents/${d.id}`, { preserveScroll: true });
</script>

<template>
    <Head :title="`${pn(e)} — ${t('em_title')}`" />
    <PageHeader :title="pn(e)" :subtitle="`${nm(e, 'job_title')} · ${t('em_dep_' + e.department)}`">
        <Link href="/employees" class="btn line"><Icon name="chevd" size="sm" />{{ t('em_back') }}</Link>
        <Link v-if="can_edit" :href="`/employees/${e.id}/edit`" class="btn line" data-act="edit"><Icon name="edit" size="sm" />{{ t('em_edit') }}</Link>
        <button v-if="can_edit && !left" type="button" class="btn line" data-act="end" @click="ending = !ending">{{ t('em_end') }}</button>
        <button v-if="can_edit && left" type="button" class="btn" data-act="rejoin" @click="returning = !returning">{{ t('em_rejoin') }}</button>
    </PageHeader>

    <div v-if="ending && !left" class="card" style="margin-bottom:16px" data-end-form>
        <div class="form">
            <div class="fld"><label>{{ t('em_end_date') }}</label><input v-model="end.end_date" class="inp" name="end_date" type="date" :min="e.left_before ?? e.join_date" :max="today" dir="ltr"><div v-if="e.left_before" class="hint" data-wrong-back>{{ t('em_end_wrong_back', { date: `\u2066${e.left_before}\u2069` }) }}</div><FieldError of="end_date" /></div>
            <div class="fld"><label>{{ t('em_end_reason') }}</label><input v-model="end.end_reason" class="inp" name="end_reason"><FieldError of="end_reason" /></div>
        </div>
        <button type="button" class="btn" style="margin-top:10px" data-act="end-confirm" @click="submitEnd">{{ t('em_end_confirm') }}</button>
    </div>
    <div v-if="returning && left" class="card" style="margin-bottom:16px" data-back-form>
        <div class="form">
            <div class="fld"><label>{{ t('em_back_on') }}</label><input v-model="backOn" class="inp" name="back_on" type="date" :min="e.end_date ? dayAfter(e.end_date) : null" :max="today" dir="ltr"><FieldError of="back_on" /></div>
        </div>
        <button type="button" class="btn" style="margin-top:10px" data-act="rejoin-confirm" @click="rejoin">{{ t('em_rejoin') }}</button>
    </div>
    <div v-if="left" class="note" style="margin-bottom:16px" data-left><Icon name="info" size="sm" /><span>{{ t('em_left_on', { date: e.end_date }) }}<template v-if="e.end_reason"> · {{ e.end_reason }}</template></span></div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('em_card_file')" acc="blue">
                <Person :name="pn(e)" :idx="e.id"><template #sub><span dir="ltr">{{ e.code }}</span></template></Person>
                <dl class="kv" style="margin-top:14px">
                    <dt>{{ t('em_col_branch') }}</dt><dd>{{ e.branch ? nm(e.branch) : '—' }}</dd>
                    <dt>{{ t('em_col_joined') }}</dt><dd dir="ltr">{{ e.join_date }}</dd>
                    <dt v-if="e.phone">{{ t('em_k_phone') }}</dt><dd v-if="e.phone" dir="ltr">{{ e.phone }}</dd>
                    <dt v-if="e.national_id">{{ t('em_k_nid') }}</dt><dd v-if="e.national_id" dir="ltr">{{ e.national_id }}</dd>
                    <dt v-if="can_salary">{{ t('em_col_salary') }}</dt><dd v-if="can_salary" dir="ltr" data-salary>{{ money(e.basic_salary) }} {{ currency }}</dd>
                    <dt v-if="e.login">{{ t('em_k_login') }}</dt><dd v-if="e.login" dir="ltr">{{ e.login.email }}</dd>
                </dl>
                <div v-if="e.notes" class="small mute" style="margin-top:12px;white-space:pre-wrap">{{ e.notes }}</div>
            </Card>

            <Card v-if="can_salary" :title="t('em_card_pay')" acc="green" data-card="pay-details">
                <dl class="kv">
                    <dt>{{ t('em_k_insured') }}</dt><dd data-insured>{{ e.insured ? t('em_yes') : t('em_no') }}</dd>
                    <dt v-if="e.insured && e.insurance_salary !== null">{{ t('em_l_ins_salary') }}</dt><dd v-if="e.insured && e.insurance_salary !== null" dir="ltr">{{ money(e.insurance_salary) }}</dd>
                    <dt>{{ t('em_k_tax') }}</dt><dd dir="ltr">{{ money(e.monthly_income_tax) }}</dd>
                </dl>
                <div v-for="kind in ['allowances', 'deductions']" :key="kind" class="small" style="margin-top:10px">
                    <b>{{ t(kind === 'allowances' ? 'em_l_allowances' : 'em_l_deductions') }}</b>
                    <div v-for="a in e[kind]" :key="a.name" class="row" :data-pay-item="kind" style="padding:2px 0"><span>{{ nm(a) }}</span><span class="sp"></span><span dir="ltr">{{ money(a.amount) }}</span></div>
                    <div v-if="!e[kind] || !e[kind].length" class="mute">—</div>
                </div>
            </Card>

            <Card v-if="documents !== null" :title="t('em_card_docs')" acc="violet" data-card="documents">
                <ul v-if="documents.length" style="list-style:none;padding:0;margin:0 0 12px">
                    <li v-for="d in documents" :key="d.id" class="row" data-document style="padding:8px 0;border-bottom:1px solid var(--line);gap:8px">
                        <Icon name="clip" size="sm" />
                        <a :href="`/employees/${e.id}/documents/${d.id}`" class="b">{{ d.name }}</a>
                        <span class="bd mute nodot">{{ t('em_doc_t_' + d.type) }}</span>
                        <span v-if="d.state === 'expired'" class="bd bad nodot" data-state="expired">{{ t('em_doc_expired') }}</span>
                        <span v-else-if="d.state === 'soon'" class="bd warn nodot" data-state="soon">{{ t('em_doc_soon') }}</span>
                        <span v-if="d.expires_on" class="xs mute" dir="ltr">{{ d.expires_on }}</span>
                        <span class="sp"></span>
                        <button type="button" class="btn ghost xs" data-act="drop-doc" @click="dropDoc(d)">{{ t('em_doc_remove') }}</button>
                    </li>
                </ul>
                <div v-else class="mute small" style="margin-bottom:12px">{{ t('em_doc_none') }}</div>
                <div class="form" style="grid-template-columns:repeat(2,1fr)">
                    <div class="fld"><label>{{ t('em_doc_type') }}</label><select v-model="doc.type" class="inp" name="type"><option v-for="k in doc_types" :key="k" :value="k">{{ t('em_doc_t_' + k) }}</option></select><FieldError of="type" /></div>
                    <div class="fld"><label>{{ t('em_doc_name') }}</label><input v-model="doc.name" class="inp" name="name"><FieldError of="name" /></div>
                    <div class="fld"><label>{{ t('em_doc_expires') }}</label><input v-model="doc.expires_on" class="inp" name="expires_on" type="date" dir="ltr"><FieldError of="expires_on" /></div>
                    <div class="fld"><label>{{ t('em_doc_file') }}</label><input ref="fileBox" class="inp" name="file" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" @change="chooseFile"><FieldError of="file" /></div>
                </div>
                <button type="button" class="btn line sm" style="margin-top:10px" data-act="upload" :disabled="!doc.file" @click="upload"><Icon name="plus" size="sm" />{{ t('em_doc_add') }}</button>
            </Card>
        </div>

        <div class="col" style="gap:16px">
            <Card v-if="balances" :title="t('em_card_leave')" acc="green" data-card="balances">
                <div v-for="k in ['annual', 'casual']" :key="k" class="row small" style="padding:4px 0" :data-balance="k">
                    <span>{{ t('em_leave_' + k) }}</span><span class="sp"></span>
                    <b dir="ltr">{{ t('em_leave_left', { left: balances[k].left, entitled: balances[k].entitled }) }}</b>
                </div>
            </Card>

            <Card :title="t('em_card_month')" acc="amber" data-card="month">
                <dl class="kv">
                    <dt>{{ t('em_m_absent') }}</dt><dd dir="ltr">{{ attendance.absent }}</dd>
                    <dt>{{ t('em_m_leave') }}</dt><dd dir="ltr">{{ attendance.leave }}</dd>
                    <dt>{{ t('em_m_late') }}</dt><dd dir="ltr">{{ attendance.late_minutes }}</dd>
                    <dt>{{ t('em_m_overtime') }}</dt><dd dir="ltr">{{ attendance.overtime_hours }}</dd>
                </dl>
            </Card>

            <Card :title="t('em_card_leaves')" acc="blue">
                <div v-for="l in leaves" :key="l.id" class="row small" data-leave style="padding:4px 0;gap:8px">
                    <span>{{ t('lv_t_' + l.type) }}</span><span class="mute" dir="ltr">{{ l.starts_on }} → {{ l.ends_on }}</span><span class="sp"></span>
                    <span class="bd nodot" :class="{ ok: l.status === 'approved', warn: l.status === 'pending', mute: l.status !== 'approved' && l.status !== 'pending' }">{{ t('lv_status_' + l.status) }}</span>
                </div>
                <div v-if="!leaves.length" class="mute small">{{ t('em_leaves_none') }}</div>
            </Card>
        </div>
    </div>
</template>
