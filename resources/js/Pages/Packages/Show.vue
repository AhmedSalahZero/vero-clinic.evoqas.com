<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { money, today } from '@/lib/format';

const props = defineProps({ package: Object, sessions: Array, invoice: Object, entries: Array, doctors: Array, can: Object, currency: String, branch: { type: Object, default: null }, credit_waiting: { type: Boolean, default: false } });   // branch: the one that sold it, when it is not the reader's
const { t, nm, pn } = useT();
const page = usePage();

const badge = (s) => ({ active: 'ok', partial: 'warn', completed: 'mute', expired: 'bad', cancelled: 'bad' }[s] ?? 'mute');
const errors = computed(() => [...new Set(Object.values(page.props?.errors ?? {}))]);

// ── a session given ──
const giving = ref(false);
const sf = useForm({ performed_on: today(), doctor_id: '', notes: '' });
const startSession = () => { Object.assign(sf, { performed_on: today(), doctor_id: '', notes: '' }); sf.clearErrors(); giving.value = true; };
const give = () => sf.post(`/packages/${props.package.id}/sessions`, { preserveScroll: true, onSuccess: () => (giving.value = false) });

// ── undo a session ──
const undoing = ref(null);
const undoReason = ref('');
const undo = () => router.post(`/package-sessions/${undoing.value.id}/void`, { reason: undoReason.value }, { preserveScroll: true, onSuccess: () => { undoing.value = null; undoReason.value = ''; } });

// ── cancel the package ──
const cancelling = ref(false);
const cancelReason = ref('');
const cancel = () => router.post(`/packages/${props.package.id}/cancel`, { reason: cancelReason.value }, { preserveScroll: true, onSuccess: () => { cancelling.value = false; cancelReason.value = ''; } });

const expire = () => router.post(`/packages/${props.package.id}/expire`, {}, { preserveScroll: true });
const accountTotal = (e, side) => e.lines.reduce((s, l) => s + l[side], 0);
</script>

<template>
    <Head :title="`${t('pk_title')} ${package.number}`" />
    <PageHeader :title="nm(package)" :subtitle="`${package.number} · ${pn(package.patient)}`">
        <Link href="/packages" class="btn ghost">{{ t('pk_back') }}</Link>
        <Link :href="`/patients/${package.patient.id}?tab=bill`" class="btn line">{{ pn(package.patient) }}</Link>
    </PageHeader>

    <div v-if="branch" class="note" role="status" style="margin-bottom:10px" data-other-branch><Icon name="info" size="sm" /><span>{{ t('pk_other_branch', { branch: nm(branch) }) }}</span></div>
    <div v-for="m in errors" :key="m" class="note bad" role="alert" style="margin-bottom:10px"><Icon name="alert" size="sm" /><span>{{ m }}</span></div>

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('pk_sessions_given')" acc="blue" pad0>
                <div style="padding:16px 18px 6px"><div class="small b"><span dir="ltr">{{ package.used }} / {{ package.total }}</span></div><div class="pbar mt2"><i :style="{ width: (package.total ? package.used / package.total * 100 : 0) + '%' }"></i></div></div>
                <div class="tw"><table class="tbl dense">
                    <tbody>
                        <tr v-for="s in sessions" :key="s.id" :class="{ 'is-off': s.status === 'voided' }">
                            <td><b>{{ t('pk_session_n', { n: s.number }) }}</b><span v-if="s.status === 'voided'" class="bd bad nodot" style="margin-inline-start:6px">{{ t('pk_void') }}</span>
                                <div class="xs mute"><span dir="ltr">{{ s.performed_on }}</span><template v-if="s.doctor"> · {{ s.doctor }}</template><template v-if="s.notes"> · {{ s.notes }}</template></div>
                                <div v-if="s.void_reason" class="xs neg">{{ s.void_reason }}</div></td>
                            <td class="num" dir="ltr"><b>{{ money(s.value) }}</b></td>
                            <td class="num"><button v-if="can.manage && s.status === 'given' && ['active', 'completed'].includes(package.status)" type="button" class="btn ghost xs" @click="undoing = s">{{ t('pk_void') }}</button></td>
                        </tr>
                        <tr v-if="!sessions.length"><td colspan="3" class="mute" style="text-align:center;padding:22px">{{ t('pk_session_none') }}</td></tr>
                    </tbody>
                </table></div>
            </Card>

            <Card :title="t('pk_entries')" acc="violet">
                <div v-for="e in entries" :key="e.id" class="jv">
                    <div class="row" style="gap:6px;flex-wrap:wrap"><b dir="ltr">{{ e.number }}</b><span class="xs mute" dir="ltr">{{ e.date }}</span><span v-if="e.reverses" class="bd warn nodot">{{ t('inv_entry_reversal') }}</span></div>
                    <div class="xs mute">{{ e.memo }}</div>
                    <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('inv_account') }}</th><th class="num">{{ t('inv_debit') }}</th><th class="num">{{ t('inv_credit') }}</th></tr></thead>
                        <tbody><tr v-for="(l, k) in e.lines" :key="k"><td><span class="xs mute" dir="ltr">{{ l.code }}</span> {{ nm(l) }}</td><td class="num" dir="ltr">{{ l.debit ? money(l.debit) : '' }}</td><td class="num" dir="ltr">{{ l.credit ? money(l.credit) : '' }}</td></tr>
                            <tr class="b"><td></td><td class="num" dir="ltr">{{ money(accountTotal(e, 'debit')) }}</td><td class="num" dir="ltr">{{ money(accountTotal(e, 'credit')) }}</td></tr></tbody></table></div>
                </div>
                <div v-if="!entries.length" class="small mute">{{ t('pk_entries_none') }}</div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="nm(package)" acc="green">
                <div class="row" style="gap:8px;flex-wrap:wrap"><span class="bd" :class="badge(package.state)">{{ t('pk_state_' + package.state) }}</span><span v-if="package.time_up" class="bd bad nodot">{{ t('pk_time_up') }}</span></div>
                <dl class="kv mt">
                    <dt>{{ t('pk_value') }}</dt><dd dir="ltr">{{ money(package.value) }}</dd>
                    <template v-if="package.discount > 0"><dt>{{ t('pk_discount') }}</dt><dd dir="ltr">− {{ money(package.discount) }}</dd></template>
                    <template v-if="package.vat > 0"><dt>{{ t('pk_vat') }}</dt><dd dir="ltr">{{ money(package.vat) }}</dd></template>
                    <dt>{{ t('pk_price') }}</dt><dd dir="ltr"><b>{{ money(package.price) }} {{ currency }}</b></dd>
                    <dt>{{ t('pk_col_paid') }}</dt><dd dir="ltr">{{ money(package.paid) }} / {{ money(package.price) }}</dd>
                    <dt>{{ t('pk_recognized') }}</dt><dd dir="ltr">{{ money(package.recognized) }}</dd>
                    <dt>{{ t('pk_unearned') }}</dt><dd dir="ltr"><b>{{ money(package.unearned) }}</b></dd>
                    <template v-if="package.released > 0"><dt>{{ t('pk_credit_released') }}</dt><dd dir="ltr">{{ money(package.released) }}</dd></template>
                    <dt>{{ t('pk_sold_on') }}</dt><dd dir="ltr">{{ package.sold_on }}</dd>
                    <dt>{{ t('pk_expires_label') }}</dt><dd dir="ltr">{{ package.expires_on ?? t('pk_never') }}</dd>
                    <dt>{{ t('pk_invoice') }}</dt><dd><component :is="invoice.can_open !== false ? Link : 'span'" :href="invoice.can_open !== false ? `/invoices/${invoice.id}` : undefined" class="b" dir="ltr">{{ invoice.number }}</component></dd>
                </dl>
                <div v-if="package.cancel_reason" class="small neg" style="margin-top:8px">{{ package.cancel_reason }}</div>
                <div v-if="package.status === 'active' && package.blocked_unpaid" class="note" style="margin-top:12px"><Icon name="info" size="sm" /><span>{{ credit_waiting ? t('bl_package_unpaid_elsewhere', { allowed: package.allowed, total: package.total }) : t('pk_allowed', { n: package.allowed }) }}</span></div>

                <div class="col" style="gap:8px;margin-top:14px">
                    <button v-if="package.can_session" type="button" class="btn green" @click="startSession"><Icon name="check" size="sm" />{{ t('pk_record') }}</button>
                    <button v-if="can.manage && package.status === 'active' && package.time_up" type="button" class="btn line" @click="expire">{{ t('pk_expire') }}</button>
                    <button v-if="can.manage && package.status === 'active'" type="button" class="btn line" @click="cancelling = true">{{ t('pk_cancel') }}</button>
                </div>
            </Card>
        </div>
    </div>

    <Modal v-if="giving" @close="giving = false">
        <form class="mdl" @submit.prevent="give" novalidate>
            <div class="mh"><h3>{{ t('pk_session_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="giving = false"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="form">
                    <div class="fld"><label>{{ t('pk_performed_on') }}</label><input v-model="sf.performed_on" class="inp" type="date" dir="ltr"><div v-if="sf.errors.performed_on" class="err">{{ sf.errors.performed_on }}</div></div>
                    <div class="fld"><label>{{ t('pk_doctor') }}</label><select v-model="sf.doctor_id" class="inp"><option value="">—</option><option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option></select></div>
                    <div class="fld full"><label>{{ t('pk_notes') }}</label><input v-model="sf.notes" class="inp"><FieldError of="notes" /></div>
                </div>
                <div class="small mute" style="margin-top:10px">{{ t('pk_session_value', { amount: `${money(package.next_value)} ${currency}` }) }}</div>
                <div v-if="sf.errors.package" class="err" style="margin-top:8px">{{ sf.errors.package }}</div>
            </div>
            <div class="mf"><button class="btn line" type="button" @click="giving = false">{{ t('cancel') }}</button><button class="btn green" type="submit" :disabled="sf.processing">{{ t('pk_record') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="undoing" @close="undoing = null">
        <form class="mdl" @submit.prevent="undo" novalidate>
            <div class="mh"><h3>{{ t('pk_void') }} — {{ t('pk_session_n', { n: undoing.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="undoing = null"><Icon name="x" /></button></div>
            <div class="mc"><div class="fld"><label>{{ t('pk_void_reason') }}</label><input v-model="undoReason" class="inp" required><FieldError of="reason package" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="undoing = null">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!undoReason.trim()">{{ t('pk_void_confirm') }}</button></div>
        </form>
    </Modal>

    <Modal v-if="cancelling" @close="cancelling = false">
        <form class="mdl" @submit.prevent="cancel" novalidate>
            <div class="mh"><h3>{{ t('pk_cancel') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="cancelling = false"><Icon name="x" /></button></div>
            <div class="mc"><div class="note" style="margin-bottom:12px"><Icon name="info" size="sm" /><span>{{ t('pk_cancel_note') }}</span></div>
                <div class="fld"><label>{{ t('pk_cancel_reason') }}</label><input v-model="cancelReason" class="inp" required><FieldError of="reason package" /></div></div>
            <div class="mf"><button class="btn line" type="button" @click="cancelling = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!cancelReason.trim()">{{ t('pk_cancel_confirm') }}</button></div>
        </form>
    </Modal>
</template>
