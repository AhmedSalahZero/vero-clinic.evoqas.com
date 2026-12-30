<script setup>
import { computed } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ accounts: Array, branch_list: Array, today: String, tabs: Array, currency: String });
const { t, nm } = useT();

const blank = () => ({ account_code: '', debit: '', credit: '' });
const form = useForm({ entry_date: props.today, memo: '', branch_id: '', lines: [blank(), blank()], files: [] });

const num = (v) => Number(v) || 0;
const debit = computed(() => form.lines.reduce((s, l) => s + num(l.debit), 0));
const credit = computed(() => form.lines.reduce((s, l) => s + num(l.credit), 0));
const diff = computed(() => Math.round((debit.value - credit.value) * 100) / 100);
const balanced = computed(() => debit.value > 0 && diff.value === 0);
const filled = computed(() => form.lines.filter((l) => l.account_code).length >= 2);
const canSend = computed(() => balanced.value && filled.value && form.memo.trim().length >= 3 && form.files.length >= 1 && !form.processing);

const add = () => form.lines.push(blank());
const remove = (i) => { if (form.lines.length > 2) form.lines.splice(i, 1); };
const pick = (e) => { form.files = Array.from(e.target.files || []); };
// a line has either a debit or a credit, never both
const onDebit = (l, e) => { if (num(e.target.value) > 0) l.credit = ''; };
const onCredit = (l, e) => { if (num(e.target.value) > 0) l.debit = ''; };

const submit = () => form.transform((d) => ({ ...d, branch_id: d.branch_id || null })).post('/auditor/closing', { forceFormData: true });
const err = computed(() => form.errors.lines || form.errors.files || form.errors.entry_date || form.errors.memo);
</script>

<template>
    <Head :title="t('ce_form_title')" />
    <PageHeader :title="t('ce_form_title')" :subtitle="t('ce_form_sub')">
        <Link href="/auditor/closing" class="btn line">{{ t('ce_back') }}</Link>
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="closing" />

    <form class="card" style="padding:16px" @submit.prevent="submit">
        <div class="toolbar">
            <div class="fld"><label>{{ t('ce_f_date') }}</label><input v-model="form.entry_date" class="inp" type="date" :max="today" dir="ltr" data-test="ce-date"></div>
            <div class="fld" style="flex:1"><label>{{ t('ce_f_memo') }}</label><input v-model="form.memo" class="inp" maxlength="255" data-test="ce-memo"></div>
            <div class="fld"><label>{{ t('ce_f_branch') }}</label>
                <select v-model="form.branch_id" class="inp" data-test="ce-branch"><option value="">{{ t('ce_f_all_branches') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select></div>
        </div>

        <div class="tw mt"><table class="tbl dense"><thead><tr><th>{{ t('ce_f_account') }}</th><th class="num">{{ t('ce_f_debit') }}</th><th class="num">{{ t('ce_f_credit') }}</th><th></th></tr></thead><tbody>
            <tr v-for="(l, i) in form.lines" :key="i" data-test="ce-line">
                <td><select v-model="l.account_code" class="inp" :aria-label="t('ce_f_account')" style="min-width:150px" data-test="ce-account"><option value=""></option><option v-for="a in accounts" :key="a.code" :value="a.code">{{ a.code }} · {{ nm(a) }}</option></select></td>
                <td><input v-model="l.debit" class="inp" :aria-label="t('ce_f_debit')" style="min-width:110px" type="number" step="0.01" min="0" dir="ltr" data-test="ce-debit" @input="onDebit(l, $event)"></td>
                <td><input v-model="l.credit" class="inp" :aria-label="t('ce_f_credit')" style="min-width:110px" type="number" step="0.01" min="0" dir="ltr" data-test="ce-credit" @input="onCredit(l, $event)"></td>
                <td><button v-if="form.lines.length > 2" type="button" class="btn sm line" data-test="ce-remove" @click="remove(i)">{{ t('ce_remove_line') }}</button></td>
            </tr>
            <tr><td><b>{{ t('ce_total') }}</b></td><td class="num" dir="ltr" data-test="ce-total-debit">{{ money(debit) }}</td><td class="num" dir="ltr" data-test="ce-total-credit">{{ money(credit) }}</td><td></td></tr>
        </tbody></table></div>
        <p class="mute" data-test="ce-balance"><span :class="{ neg: !balanced }">{{ balanced ? t('ce_balanced') : t('ce_unbalanced', { diff: money(Math.abs(diff)) }) }}</span> · {{ t('ce_no_cash_hint') }}</p>
        <button type="button" class="btn line sm" data-test="ce-add" @click="add">{{ t('ce_add_line') }}</button>

        <div class="fld mt"><label>{{ t('ce_f_files') }}</label><input type="file" multiple accept=".pdf,.jpg,.jpeg,.png" data-test="ce-files" @change="pick"></div>
        <p v-if="err" class="err" role="alert" data-test="ce-error">{{ err }}</p>
        <button class="btn mt" type="submit" :disabled="!canSend" data-test="ce-submit">{{ t('ce_submit') }}</button>
    </form>
</template>
