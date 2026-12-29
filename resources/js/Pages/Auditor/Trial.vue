<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ as_of: String, trial: Object, tabs: Array, currency: String });
const { t, nm } = useT();
const asOf = ref(props.as_of);
const apply = () => router.get('/auditor/trial', { as_of: asOf.value || undefined }, { preserveScroll: true, preserveState: true, replace: true });
</script>

<template>
    <Head :title="t('au_tab_trial')" />
    <PageHeader :title="t('au_title')" :subtitle="t('au_sub')">
        <ExportButtons />
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="trial" />

    <form class="toolbar" @submit.prevent="apply">
        <div class="fld"><label>{{ t('au_as_of') }}</label><input v-model="asOf" class="inp" type="date" dir="ltr" data-test="au-as-of"></div>
        <button class="btn" type="submit">{{ t('au_apply') }}</button>
    </form>

    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('au_col_name') }}</th><th class="num">{{ t('au_col_debit') }}</th><th class="num">{{ t('au_col_credit') }}</th></tr></thead>
        <tbody>
            <tr v-for="r in trial.rows" :key="r.code" data-test="au-trial-row">
                <td><Link :href="`/auditor/ledger/${r.code}`" class="b" dir="ltr" style="text-align:start">{{ r.code }}</Link> {{ nm(r) }}</td>
                <td class="num" dir="ltr">{{ r.debit ? money(r.debit) : '' }}</td><td class="num" dir="ltr">{{ r.credit ? money(r.credit) : '' }}</td>
            </tr>
            <tr v-if="!trial.rows.length"><td colspan="3" class="mute" style="text-align:center;padding:32px">{{ t('au_none') }}</td></tr>
            <tr><td><b>{{ t('au_total') }}</b></td><td class="num" dir="ltr"><b data-test="au-trial-debit">{{ money(trial.debit) }}</b></td><td class="num" dir="ltr"><b data-test="au-trial-credit">{{ money(trial.credit) }}</b></td></tr>
        </tbody>
    </table></div>
    <p class="mt"><span class="bd nodot" :class="trial.balanced ? 'ok' : 'bad'" data-test="au-trial-status">{{ trial.balanced ? t('au_trial_ok') : t('au_trial_bad', { n: money(Math.abs(trial.difference)) }) }}</span></p>
</template>
