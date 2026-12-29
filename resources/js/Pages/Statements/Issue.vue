<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ issued: Array, branch_list: Array, defaults: Object, today: String });
const { t, nm } = useT();

const q = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : new URLSearchParams();
const form = useForm({ from: q.get('from') || props.defaults.from, to: q.get('to') || props.defaults.to, branch_id: '', compare: true });
const submit = () => form.transform((d) => ({ ...d, branch_id: d.branch_id || null })).post('/statements/issue');
const err = () => form.errors.from || form.errors.to || form.errors.branch_id;
</script>

<template>
    <Head :title="t('st_issue_title')" />
    <PageHeader :title="t('st_issue_title')" :subtitle="t('st_issue_sub')">
        <Link href="/statements" class="btn line" data-test="st-back">{{ t('st_back') }}</Link>
    </PageHeader>

    <form class="card" style="padding:18px;margin-bottom:22px" @submit.prevent="submit">
        <div class="toolbar">
            <div class="fld"><label>{{ t('st_from') }}</label><input v-model="form.from" class="inp" type="date" dir="ltr" :max="today" data-test="st-i-from"></div>
            <div class="fld"><label>{{ t('st_to') }}</label><input v-model="form.to" class="inp" type="date" dir="ltr" :max="today" data-test="st-i-to"></div>
            <div v-if="branch_list.length > 1" class="fld"><label>{{ t('st_branch') }}</label>
                <select v-model="form.branch_id" class="inp" data-test="st-i-branch"><option value="">{{ t('st_all_branches') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select>
            </div>
            <div class="fld"><label>{{ t('st_compare') }}</label><button type="button" class="sw" :class="{ on: form.compare }" role="switch" :aria-checked="form.compare" :aria-label="t('st_compare')" data-test="st-i-compare" @click="form.compare = !form.compare"></button></div>
            <button class="btn" type="submit" :disabled="form.processing || !form.from || !form.to" data-test="st-i-submit">{{ t('st_issue_btn') }}</button>
        </div>
        <p class="mute" style="margin:8px 0 0">{{ t('st_issue_note') }} {{ t('st_branch_note') }}</p>
        <p v-if="err()" class="err" data-test="st-i-error">{{ err() }}</p>
    </form>

    <h2>{{ t('st_issued_list') }}</h2>
    <div class="tw"><table class="tbl dense">
        <tbody>
            <tr v-for="i in issued" :key="i.id" data-test="st-issued">
                <td><b dir="ltr">{{ i.number }}</b> <span v-if="i.is_draft" class="bd warn nodot">{{ t('st_draft') }}</span></td>
                <td dir="ltr">{{ i.from }} → {{ i.to }}</td>
                <td>{{ i.branch ? nm(i.branch) : t('st_all_branches') }}</td>
                <td>{{ i.prepared_by }} · <span dir="ltr">{{ i.issued_on }}</span></td>
                <td class="num"><Link :href="`/statements/issued/${i.id}`" class="btn sm line">{{ t('st_open') }}</Link></td>
            </tr>
            <tr v-if="!issued.length"><td colspan="5" class="mute" style="text-align:center;padding:32px" data-test="st-none">{{ t('st_none') }}</td></tr>
        </tbody>
    </table></div>
</template>
