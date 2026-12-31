<script setup>
import { computed, reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { summarize, overWrittenOff, hasAnything, payload, usedCash, usedRows } from '@/lib/openingBalance';

// The one-time "what the clinic already has" form. Plain words only — no accounting terms on this screen.
const props = defineProps({ prefill: { type: Object, default: null }, insurers: { type: Array, default: () => [] }, suppliers: { type: Array, default: () => [] }, branch_list: Array, currency: String, today: String, patients: { type: Object, default: () => ({}) }, opening: { type: Object, default: null } });
const { t } = useT();
const page = usePage();
const isAr = () => page.props.locale === 'ar';
const bname = (b) => (isAr() && b.name_ar ? b.name_ar : b.name);

const asOf = ref(props.today);
const form = reactive({
    cash: props.branch_list.map((b) => ({ branch_id: b.id, amount: '' })),
    bank: '',
    stock: '',
    equipment: [],
    owing: [],
    advances: [],
    insurers: [],
    suppliers: [],
});
// lines brought in from an Excel file: put on the form to be checked, then saved as usual
const fromFile = ref(0);
if (props.prefill) {
    for (const k of ['owing', 'advances', 'insurers', 'suppliers', 'equipment']) {
        for (const row of props.prefill[k] ?? []) { form[k].push({ ...row }); fromFile.value++; }
    }
}
const errors = computed(() => page.props.errors ?? {});
const sum = computed(() => summarize(form));
const ready = computed(() => hasAnything(form) && !form.equipment.some(overWrittenOff));
const saving = ref(false);
const cashSent = ref([]);     // the branches in the order they were sent: a branch left empty is not among them
const cashError = (row) => errors.value[`cash.${cashSent.value.indexOf(row.branch_id)}.amount`];

const addEquipment = () => form.equipment.push({ name: '', group: 'medical', cost: '', accumulated: '' });
const removeEquipment = (i) => form.equipment.splice(i, 1);
const addRow = (list) => form[list].push({ patient: null, amount: '' });
const addParty = (list) => form[list].push({ id: '', amount: '' });
const removeRow = (list, i) => form[list].splice(i, 1);

const save = () => {
    if (!ready.value || saving.value) return;
    saving.value = true;
    Object.assign(form, usedRows(form));
    cashSent.value = usedCash(form.cash).map((c) => c.branch_id);
    router.post('/opening-balances', payload(asOf.value, form), { preserveScroll: true, onFinish: () => (saving.value = false) });
};

// clearing
const clearing = ref(false);
const reason = ref('');
const doClear = () => {
    if (!reason.value.trim()) return;
    router.post(`/opening-balances/${props.opening.id}/clear`, { reason: reason.value }, { preserveScroll: true, onSuccess: () => { clearing.value = false; reason.value = ''; } });
};

const branchOf = (id) => props.branch_list.find((b) => b.id === id);
const doneCash = computed(() => (props.opening?.data?.cash ?? []).filter((c) => Number(c.amount) > 0));
const doneEquipment = computed(() => props.opening?.data?.equipment ?? []);
const doneOwing = computed(() => props.opening?.data?.owing ?? []);
const doneAdvances = computed(() => props.opening?.data?.advances ?? []);
const doneInsurers = computed(() => props.opening?.data?.insurers ?? []);
const doneSuppliers = computed(() => props.opening?.data?.suppliers ?? []);
const partyName = (list, id) => { const p = list.find((x) => x.id === Number(id)); return p ? (isAr() && p.name_ar ? p.name_ar : p.name) : '—'; };
const pname = (id) => { const p = props.patients?.[id]; return p ? (isAr() && p.name_ar ? p.name_ar : p.name) : '—'; };
</script>

<template>
    <Head :title="t('ob_title')" />
    <PageHeader :title="t('ob_title')" :subtitle="t('ob_sub')" />

    <!-- already saved -->
    <div v-if="opening" class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('ob_done_title')" acc="green">
                <p class="mute mb">{{ t('ob_done_sub', { date: opening.as_of }) }} · {{ t('ob_done_note') }}</p>
                <dl class="kv" data-test="ob-done">
                    <template v-for="c in doneCash" :key="c.branch_id">
                        <dt>{{ t('ob_done_cash', { branch: branchOf(c.branch_id) ? bname(branchOf(c.branch_id)) : '—' }) }}</dt><dd dir="ltr">{{ money(c.amount) }} {{ currency }}</dd>
                    </template>
                    <template v-if="Number(opening.data.bank) > 0"><dt>{{ t('ob_sum_bank') }}</dt><dd dir="ltr">{{ money(opening.data.bank) }} {{ currency }}</dd></template>
                    <template v-if="Number(opening.data.stock) > 0"><dt>{{ t('ob_sum_stock') }}</dt><dd dir="ltr">{{ money(opening.data.stock) }} {{ currency }}</dd></template>
                    <template v-for="(r, i) in doneOwing" :key="'o' + i"><dt>{{ t('ob_done_owing', { patient: pname(r.patient_id) }) }}</dt><dd dir="ltr">{{ money(r.amount) }} {{ currency }}</dd></template>
                    <template v-for="(r, i) in doneAdvances" :key="'a' + i"><dt>{{ t('ob_done_ahead', { patient: pname(r.patient_id) }) }}</dt><dd dir="ltr">{{ money(r.amount) }} {{ currency }}</dd></template>
                    <template v-for="(r, i) in doneInsurers" :key="'i' + i"><dt>{{ t('ob_done_insurer', { name: partyName(insurers, r.insurer_id) }) }}</dt><dd dir="ltr">{{ money(r.amount) }} {{ currency }}</dd></template>
                    <template v-for="(r, i) in doneSuppliers" :key="'s' + i"><dt>{{ t('ob_done_supplier', { name: partyName(suppliers, r.supplier_id) }) }}</dt><dd dir="ltr">{{ money(r.amount) }} {{ currency }}</dd></template>
                    <template v-for="(e, i) in doneEquipment" :key="i"><dt>{{ e.name }}</dt><dd dir="ltr">{{ money(Number(e.cost) - Number(e.accumulated || 0)) }} {{ currency }}</dd></template>
                </dl>
            </Card>
        </div>
        <div class="col sticky" style="gap:16px">
            <Card :title="t('ob_summary')" acc="blue">
                <dl class="kv">
                    <dt>{{ t('ob_sum_total') }}</dt><dd dir="ltr">{{ money(opening.assets) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_owes') }}</dt><dd dir="ltr">{{ money(opening.liabilities) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_equity') }}</dt><dd dir="ltr"><b>{{ money(opening.equity) }} {{ currency }}</b></dd>
                </dl>
                <div v-if="opening.blocked" class="note mt" role="status"><Icon name="lock" size="sm" /><span>{{ opening.blocked }}</span></div>
                <button v-else class="btn line" type="button" style="width:100%;margin-top:16px" @click="clearing = true">{{ t('ob_clear') }}</button>
            </Card>
        </div>
    </div>

    <!-- the form -->
    <div v-else-if="fromFile" class="note" style="margin-bottom:16px" data-from-file><Icon name="info" size="sm" /><span>{{ t('im_on_form', { n: fromFile }) }}<template v-if="prefill && prefill.skipped"> {{ t('im_on_form_skipped', { n: prefill.skipped }) }}</template></span></div>
    <div v-else-if="!opening" class="row" style="margin-bottom:12px"><a href="/imports/opening" class="btn line sm" data-act="import-opening"><Icon name="download" size="sm" />{{ t('im_from_excel') }}</a></div>
    <form v-if="!opening" class="grid g-21" @submit.prevent="save" novalidate>
        <div class="col" style="gap:16px;min-width:0">
            <Card :title="t('ob_as_of')" acc="blue">
                <div class="fld"><input v-model="asOf" class="inp" type="date" dir="ltr" :max="today" :aria-label="t('ob_as_of')" data-test="ob-date"><div class="hint">{{ t('ob_as_of_hint') }}</div>
                    <div v-if="errors.as_of" class="err">{{ errors.as_of }}</div></div>
            </Card>

            <Card :title="t('ob_cash_title')" acc="green">
                <p class="mute mb">{{ t('ob_cash_help') }}</p>
                <div v-if="!branch_list.length" class="mute">{{ t('ob_no_branch') }}</div>
                <div class="form">
                    <div v-for="(row, i) in form.cash" :key="row.branch_id" class="fld">
                        <label>{{ bname(branch_list[i]) }} ({{ currency }})</label>
                        <input v-model="row.amount" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="ob-cash">
                        <div v-if="cashError(row)" class="err">{{ cashError(row) }}</div>
                    </div>
                </div>
            </Card>

            <Card :title="t('ob_bank_title')" acc="teal">
                <p class="mute mb">{{ t('ob_bank_help') }}</p>
                <div class="fld"><label>{{ t('ob_bank_label') }} ({{ currency }})</label><input v-model="form.bank" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="ob-bank">
                    <div v-if="errors.bank" class="err">{{ errors.bank }}</div></div>
            </Card>

            <Card :title="t('ob_stock_title')" acc="amber">
                <p class="mute mb">{{ t('ob_stock_help') }}</p>
                <div class="fld"><label>{{ t('ob_stock_label') }} ({{ currency }})</label><input v-model="form.stock" class="inp" type="number" min="0" step="0.01" dir="ltr" data-test="ob-stock">
                    <div v-if="errors.stock" class="err">{{ errors.stock }}</div></div>
            </Card>

            <Card :title="t('ob_equipment_title')" acc="blue">
                <p class="mute mb">{{ t('ob_equipment_help') }}</p>
                <div v-for="(e, i) in form.equipment" :key="i" class="form mb" style="border-bottom:1px solid var(--line);padding-bottom:12px" data-test="ob-equipment">
                    <div class="fld"><label>{{ t('ob_eq_name') }}</label><input v-model="e.name" class="inp" :placeholder="t('ob_eq_name_ph')">
                        <div v-if="errors['equipment.' + i + '.name']" class="err">{{ errors['equipment.' + i + '.name'] }}</div></div>
                    <div class="fld"><label>{{ t('ob_eq_group') }}</label>
                        <select v-model="e.group" class="inp"><option value="medical">{{ t('ob_eq_medical') }}</option><option value="furniture">{{ t('ob_eq_furniture') }}</option></select></div>
                    <div class="fld"><label>{{ t('ob_eq_cost') }} ({{ currency }})</label><input v-model="e.cost" class="inp" type="number" min="0" step="0.01" dir="ltr">
                        <div v-if="errors['equipment.' + i + '.cost']" class="err">{{ errors['equipment.' + i + '.cost'] }}</div></div>
                    <div class="fld"><label>{{ t('ob_eq_accumulated') }} ({{ currency }})</label><input v-model="e.accumulated" class="inp" type="number" min="0" step="0.01" dir="ltr">
                        <div class="hint">{{ t('ob_eq_accumulated_hint') }}</div>
                        <div v-if="overWrittenOff(e)" class="err" data-test="ob-too-much">{{ t('ob_depreciated_too_much') }}</div>
                        <div v-else-if="errors['equipment.' + i + '.accumulated']" class="err">{{ errors['equipment.' + i + '.accumulated'] }}</div></div>
                    <div><button type="button" class="btn line" @click="removeEquipment(i)"><Icon name="x" size="sm" />{{ t('ob_eq_remove') }}</button></div>
                </div>
                <button type="button" class="btn line" data-test="ob-add" @click="addEquipment"><Icon name="plus" size="sm" />{{ t('ob_eq_add') }}</button>
            </Card>

            <Card v-for="g in [{ k: 'owing', title: 'ob_owing_title', help: 'ob_owing_help', add: 'ob_owing_add', acc: 'amber' }, { k: 'advances', title: 'ob_adv_title', help: 'ob_adv_help', add: 'ob_adv_add', acc: 'teal' }]" :key="g.k" :title="t(g.title)" :acc="g.acc">
                <p class="mute mb">{{ t(g.help) }}</p>
                <div v-for="(r, i) in form[g.k]" :key="i" class="form mb" style="border-bottom:1px solid var(--line);padding-bottom:12px" :data-test="'ob-' + g.k">
                    <div class="fld full"><label>{{ t('ob_patient') }}</label><PatientPicker v-model="r.patient" search-url="/billing/patients" />
                        <div v-if="errors[g.k + '.' + i + '.patient_id']" class="err">{{ errors[g.k + '.' + i + '.patient_id'] }}</div></div>
                    <div class="fld"><label>{{ t('ob_amount') }} ({{ currency }})</label><input v-model="r.amount" class="inp" type="number" min="0" step="0.01" dir="ltr">
                        <div v-if="errors[g.k + '.' + i + '.amount']" class="err">{{ errors[g.k + '.' + i + '.amount'] }}</div></div>
                    <div><button type="button" class="btn line" @click="removeRow(g.k, i)"><Icon name="x" size="sm" />{{ t('ob_eq_remove') }}</button></div>
                </div>
                <button type="button" class="btn line" :data-test="'ob-add-' + g.k" @click="addRow(g.k)"><Icon name="plus" size="sm" />{{ t(g.add) }}</button>
            </Card>

            <Card v-for="g in [{ k: 'insurers', list: insurers, title: 'ob_ins_title', help: 'ob_ins_help', add: 'ob_ins_add', pick: 'ob_ins_pick', acc: 'blue' }, { k: 'suppliers', list: suppliers, title: 'ob_sup_title', help: 'ob_sup_help', add: 'ob_sup_add', pick: 'ob_sup_pick', acc: 'red' }]" :key="g.k" :title="t(g.title)" :acc="g.acc">
                <p class="mute mb">{{ t(g.help) }}</p>
                <div v-for="(r, i) in form[g.k]" :key="i" class="form mb" style="border-bottom:1px solid var(--line);padding-bottom:12px" :data-test="'ob-' + g.k">
                    <div class="fld"><label>{{ t(g.pick) }}</label>
                        <select v-model="r.id" class="inp" :data-test="'ob-' + g.k + '-pick'"><option value=""></option><option v-for="x in g.list" :key="x.id" :value="x.id">{{ isAr() && x.name_ar ? x.name_ar : x.name }}</option></select>
                        <div v-if="errors[g.k + '.' + i + '.' + (g.k === 'insurers' ? 'insurer_id' : 'supplier_id')]" class="err">{{ errors[g.k + '.' + i + '.' + (g.k === 'insurers' ? 'insurer_id' : 'supplier_id')] }}</div></div>
                    <div class="fld"><label>{{ t('ob_amount') }} ({{ currency }})</label><input v-model="r.amount" class="inp" type="number" min="0" step="0.01" dir="ltr" :data-test="'ob-' + g.k + '-amount'">
                        <div v-if="errors[g.k + '.' + i + '.amount']" class="err">{{ errors[g.k + '.' + i + '.amount'] }}</div></div>
                    <div><button type="button" class="btn line" @click="removeRow(g.k, i)"><Icon name="x" size="sm" />{{ t('ob_eq_remove') }}</button></div>
                </div>
                <div v-if="!g.list.length" class="hint">{{ t(g.k === 'insurers' ? 'ob_ins_none' : 'ob_sup_none') }}</div>
                <button v-else type="button" class="btn line" :data-test="'ob-add-' + g.k" @click="addParty(g.k)"><Icon name="plus" size="sm" />{{ t(g.add) }}</button>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('ob_summary')" acc="green">
                <dl class="kv" data-test="ob-summary">
                    <dt>{{ t('ob_sum_cash') }}</dt><dd dir="ltr">{{ money(sum.cash) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_bank') }}</dt><dd dir="ltr">{{ money(sum.bank) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_stock') }}</dt><dd dir="ltr">{{ money(sum.stock) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_equipment') }}</dt><dd dir="ltr">{{ money(sum.equipment) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_patients_owe') }}</dt><dd dir="ltr">{{ money(sum.owing) }} {{ currency }}</dd>
                    <dt>{{ t('ob_sum_insurers_owe') }}</dt><dd dir="ltr" data-test="ob-sum-insurers">{{ money(sum.insurers) }} {{ currency }}</dd>
                    <dt><b>{{ t('ob_sum_total') }}</b></dt><dd dir="ltr"><b data-test="ob-assets">{{ money(sum.assets) }} {{ currency }}</b></dd>
                    <dt>{{ t('ob_sum_owes') }} <span class="mute xs">({{ t('ob_sum_owes_what') }})</span></dt><dd dir="ltr">{{ money(sum.liabilities) }} {{ currency }}</dd>
                    <dt><b>{{ t('ob_sum_equity') }}</b></dt><dd dir="ltr"><b data-test="ob-equity">{{ money(sum.equity) }} {{ currency }}</b></dd>
                </dl>
                <div class="hint mt">{{ t('ob_sum_equity_hint') }}</div>
                <div v-if="errors.amounts" class="err" data-test="ob-error">{{ errors.amounts }}</div><div v-if="errors.equipment" class="err">{{ errors.equipment }}</div>
                <button class="btn" type="submit" style="width:100%;margin-top:16px" :disabled="!ready || saving" data-test="ob-save"><Icon name="check" size="sm" />{{ t('ob_save') }}</button>
                <div class="hint mt">{{ t('ob_save_hint') }}</div>
            </Card>
        </div>
    </form>

    <Modal v-if="clearing" class="no-print" @close="clearing = false">
        <form class="mdl" @submit.prevent="doClear" novalidate>
            <div class="mh"><h3>{{ t('ob_clear_title') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="clearing = false"><Icon name="x" /></button></div>
            <div class="mc"><p class="mute mb">{{ t('ob_clear_text') }}</p><div class="fld"><label>{{ t('ob_clear_reason') }}</label><input v-model="reason" class="inp" required data-test="ob-reason"></div>
                <div v-if="errors.reason || errors.clear" class="err" data-test="ob-clear-error">{{ errors.reason || errors.clear }}</div></div>
            <div class="mf"><button class="btn line" type="button" @click="clearing = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!reason.trim()" data-test="ob-clear-confirm">{{ t('ob_clear_confirm') }}</button></div>
        </form>
    </Modal>
</template>
