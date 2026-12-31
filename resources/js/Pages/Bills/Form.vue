<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { billPayload, billTotals } from '@/lib/payables';

const props = defineProps({ suppliers: Array, categories: Array, branch_list: Array, branch: Number, all_branches: Boolean, currency: String, today: String, vat: Object, wht: Object });
const { t, nm } = useT();

const blank = () => ({ category_id: '', description: '', amount: '' });
const form = useForm({
    supplier_id: '', supplier_ref: '', bill_date: props.today, due_date: '', lines: [blank()], vat: false, wht: false, wht_rate: props.wht.rate, notes: '', branch_id: props.all_branches ? '' : props.branch, receipt: null,
});
const totals = computed(() => billTotals(form.lines, { vatOn: form.vat, vatRate: props.vat.rate, whtOn: form.wht, whtRate: form.wht_rate }));
const ready = computed(() => form.supplier_id && totals.value.net > 0 && form.lines.every((l) => Number(l.amount) <= 0 || (String(l.description).trim() !== '' && l.category_id)));
const onFile = (e) => { form.receipt = e.target.files?.[0] ?? null; };
const addLine = () => form.lines.push(blank());
const removeLine = (i) => form.lines.splice(i, 1);
const save = () => form.transform((d) => billPayload(d)).post('/bills', { forceFormData: true, preserveScroll: true });

// a supplier can be added without leaving the form
const adding = ref(false);
const newName = ref('');
const addSupplier = () => { if (newName.value.trim()) router.post('/suppliers', { name: newName.value.trim() }, { preserveState: true, preserveScroll: true, onSuccess: () => { adding.value = false; newName.value = ''; } }); };
const err = (k) => form.errors[k];
</script>

<template>
    <Head :title="t('px_bf_title')" />
    <PageHeader :title="t('px_bf_title')" :subtitle="t('px_bf_sub')"><Link href="/bills" class="btn line">{{ t('cancel') }}</Link></PageHeader>

    <form class="grid g-21" novalidate @submit.prevent="save">
        <div class="col" style="gap:16px;min-width:0">
            <Card acc="blue">
                <div class="form">
                    <div class="fld"><label>{{ t('px_bf_supplier') }}</label>
                        <select v-model="form.supplier_id" class="inp" data-test="px-supplier"><option value="">—</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ nm(s) }}</option></select>
                        <button type="button" class="btn ghost xs" data-test="px-add-supplier" @click="adding = !adding">{{ t('px_supplier_new') }}</button>
                        <div v-if="adding" class="row" style="gap:8px;margin-top:8px"><input v-model="newName" class="inp" :placeholder="t('px_s_name')" :aria-label="t('px_s_name')" data-test="px-new-supplier-name"><button type="button" class="btn sm" data-test="px-new-supplier-save" @click="addSupplier">{{ t('save') }}</button></div><FieldError of="name" />
                        <div v-if="err('supplier_id')" class="err">{{ err('supplier_id') }}</div></div>
                    <div class="fld"><label>{{ t('px_bf_ref') }}</label><input v-model="form.supplier_ref" class="inp" dir="ltr"><FieldError of="supplier_ref" /></div>
                    <div v-if="branch_list.length > 1" class="fld"><label>{{ t('px_f_branch') }}</label><select v-model="form.branch_id" class="inp" data-test="px-branch"><option value="">{{ t('fa_shared') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select><FieldError of="branch_id" /></div>
                    <div class="fld"><label>{{ t('px_bf_date') }}</label><input v-model="form.bill_date" class="inp" type="date" dir="ltr" :max="today" data-test="px-bill-date"><div v-if="err('bill_date')" class="err">{{ err('bill_date') }}</div></div>
                    <div class="fld"><label>{{ t('px_bf_due') }}</label><input v-model="form.due_date" class="inp" type="date" dir="ltr" data-test="px-due"><div v-if="err('due_date')" class="err">{{ err('due_date') }}</div></div>
                </div>
            </Card>

            <Card :title="t('px_bf_lines')" acc="amber">
                <div v-for="(l, i) in form.lines" :key="i" class="form mb" style="border-bottom:1px solid var(--line);padding-bottom:12px" data-test="px-line">
                    <div class="fld"><label>{{ t('px_bf_line_cat') }}</label><select v-model="l.category_id" class="inp" data-test="px-line-category"><option value="" disabled>{{ t('lx_pick_supplier') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ nm(c) }}</option></select><FieldError :of="`lines.${i}.category_id`" /></div>
                    <div class="fld"><label>{{ t('px_bf_line_desc') }}</label><input v-model="l.description" class="inp"><div v-if="err('lines.' + i + '.description')" class="err">{{ err('lines.' + i + '.description') }}</div></div>
                    <div class="fld"><label>{{ t('px_bf_line_amount') }} ({{ currency }})</label><input v-model="l.amount" class="inp" type="number" min="0" step="0.01" dir="ltr"><div v-if="err('lines.' + i + '.amount')" class="err">{{ err('lines.' + i + '.amount') }}</div></div>
                    <div v-if="form.lines.length > 1"><button type="button" class="btn line" @click="removeLine(i)"><Icon name="x" size="sm" />{{ t('px_bf_remove_line') }}</button></div>
                </div>
                <button type="button" class="btn line" data-test="px-add-line" @click="addLine"><Icon name="plus" size="sm" />{{ t('px_bf_add_line') }}</button>
                <div v-if="err('lines')" class="err">{{ err('lines') }}</div>
            </Card>

            <Card acc="teal">
                <div v-if="vat.on" class="setup-row"><div style="flex:1">{{ t('px_bf_vat', { rate: vat.rate }) }}</div>
                    <button type="button" class="sw" :class="{ on: form.vat }" role="switch" :aria-checked="form.vat" :aria-label="t('px_bf_vat', { rate: vat.rate })" data-test="px-vat" @click="form.vat = !form.vat"></button></div>
                <div v-if="wht.on" class="setup-row"><div style="flex:1">{{ t('px_bf_wht') }}</div>
                    <button type="button" class="sw" :class="{ on: form.wht }" role="switch" :aria-checked="form.wht" :aria-label="t('px_bf_wht')" data-test="px-wht" @click="form.wht = !form.wht"></button></div>
                <div v-if="wht.on && form.wht" class="fld" style="margin-top:12px"><label>{{ t('px_bf_wht_rate') }}</label><input v-model="form.wht_rate" class="inp" type="number" min="0" max="100" step="0.01" dir="ltr" data-test="px-wht-rate"><FieldError of="wht_rate" /></div>
                <div class="fld" style="margin-top:12px"><label>{{ t('px_bf_notes') }}</label><input v-model="form.notes" class="inp"><FieldError of="notes" /></div>
                <div class="fld" style="margin-top:12px"><label>{{ t('px_f_receipt') }}</label><input class="inp" type="file" accept="image/*,application/pdf" @change="onFile"><div v-if="err('receipt')" class="err">{{ err('receipt') }}</div></div>
            </Card>
        </div>

        <div class="col sticky" style="gap:16px">
            <Card :title="t('px_bf_title')" acc="green">
                <dl class="kv" data-test="px-summary">
                    <dt>{{ t('px_sum_net') }}</dt><dd dir="ltr">{{ money(totals.net) }} {{ currency }}</dd>
                    <dt>{{ t('px_sum_vat') }}</dt><dd dir="ltr" data-test="px-sum-vat">{{ money(totals.vat) }} {{ currency }}</dd>
                    <dt>{{ t('px_sum_wht') }}</dt><dd dir="ltr" data-test="px-sum-wht">{{ money(totals.wht) }} {{ currency }}</dd>
                    <dt><b>{{ t('px_sum_payable') }}</b></dt><dd dir="ltr"><b data-test="px-sum-payable">{{ money(totals.payable) }} {{ currency }}</b></dd>
                </dl>
                <button class="btn" type="submit" style="width:100%;margin-top:16px" :disabled="form.processing || !ready" data-test="px-save"><Icon name="check" size="sm" />{{ t('px_bf_save') }}</button>
            </Card>
        </div>
    </form>
</template>
