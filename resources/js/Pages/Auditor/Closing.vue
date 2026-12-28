<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

defineProps({ years: Array, adjustments: Array, can_create: Boolean, tabs: Array, currency: String });
const { t } = useT();
const badge = (s) => ({ approved: 'ok', pending: 'warn', rejected: 'bad' }[s]);
</script>

<template>
    <Head :title="t('ce_title')" />
    <PageHeader :title="t('ce_title')" :subtitle="t('ce_sub')">
        <Link v-if="can_create" href="/auditor/closing/new" class="btn" data-test="ce-new">{{ t('ce_new') }}</Link>
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="closing" />

    <h3>{{ t('ce_years') }}</h3>
    <div class="tw"><table class="tbl dense"><tbody>
        <tr v-for="y in years" :key="y.year" data-test="ce-year">
            <td><b dir="ltr">{{ y.year }}</b></td>
            <td><span class="bd nodot" :class="y.status === 'closed' ? 'ok' : 'mute'">{{ y.status === 'closed' ? t('ce_year_closed') : t('ce_year_reopened') }}</span></td>
            <td class="num" dir="ltr">{{ money(y.profit) }} {{ currency }}</td>
            <td dir="ltr">{{ y.closed_at }}</td>
            <td><Link v-if="y.entry_id" :href="`/auditor/journal/${y.entry_id}`" class="btn sm line">{{ t('ce_open_entry') }}</Link></td>
        </tr>
        <tr v-if="!years.length"><td colspan="5" class="mute" style="text-align:center;padding:20px" data-test="ce-no-years">{{ t('ce_no_years') }}</td></tr>
    </tbody></table></div>

    <h3 class="mt">{{ t('ce_adjustments') }}</h3>
    <div class="tw"><table class="tbl dense"><thead><tr>
        <th>{{ t('ce_col_number') }}</th><th>{{ t('ce_col_date') }}</th><th>{{ t('ce_col_memo') }}</th><th class="num">{{ t('ce_col_total') }}</th><th>{{ t('ce_col_by') }}</th><th>{{ t('ce_col_status') }}</th>
    </tr></thead><tbody>
        <tr v-for="a in adjustments" :key="a.id" data-test="ce-adjustment">
            <td><Link :href="`/auditor/closing/adjustments/${a.id}`" dir="ltr"><b>{{ a.number }}</b></Link></td>
            <td dir="ltr">{{ a.date }}</td><td>{{ a.memo }}</td><td class="num" dir="ltr">{{ money(a.total) }}</td><td>{{ a.by }}</td>
            <td><span class="bd nodot" :class="badge(a.status)" data-test="ce-status">{{ t('ce_status_' + a.status) }}</span></td>
        </tr>
        <tr v-if="!adjustments.length"><td colspan="6" class="mute" style="text-align:center;padding:20px" data-test="ce-no-adjustments">{{ t('ce_no_adjustments') }}</td></tr>
    </tbody></table></div>
</template>
