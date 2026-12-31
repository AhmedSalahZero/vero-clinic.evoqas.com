<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { ageShort } from '@/lib/age';

// The printed laboratory result or radiology report.
const props = defineProps({ inv: Object, clinic: Object });
const { t, tt, nm, pn } = useT();
const isLab = props.inv.kind === 'lab';
const rows = props.inv.results.filter((r) => r.value !== null && r.value !== '');
const MARK = { high: 'H', low: 'L' };
const print = () => window.print();
</script>

<template>
    <Head :title="`${t(isLab ? 'lx_report_lab' : 'lx_report_rad')} ${inv.number}`" />
    <PageHeader class="no-print" :title="inv.number" :subtitle="`${nm(inv)} · ${pn(inv.patient)}`">
        <Link :href="`/investigations/${inv.id}`" class="btn ghost">{{ t('lx_back') }}</Link>
        <button type="button" class="btn" data-act="print" @click="print"><Icon name="print" size="sm" />{{ t('lx_btn_print') }}</button>
    </PageHeader>

    <div class="paper">
        <div class="hd">
            <div><b style="font-size:20px">{{ tt(clinic.name, clinic.name_ar) }}</b>
                <div v-if="clinic.phone" class="small" dir="ltr">{{ clinic.phone }}</div></div>
            <div style="text-align:end"><div style="font-size:12px;letter-spacing:.06em;text-transform:uppercase">{{ t(isLab ? 'lx_report_lab' : 'lx_report_rad') }}</div>
                <b style="font-size:18px" dir="ltr">{{ inv.number }}</b><div class="small" dir="ltr">{{ inv.released_at }}</div></div>
        </div>

        <div class="small" style="margin-top:6px;display:flex;gap:30px;flex-wrap:wrap">
            <div>{{ t('lx_report_patient') }}<br><b>{{ pn(inv.patient) }}</b><br><span dir="ltr">{{ inv.patient.code }}</span></div>
            <div v-if="inv.patient_full && inv.patient_full.age !== null">{{ t('lx_report_age') }}<br><b>{{ ageShort(t, inv.patient_full) }}</b></div>
            <div v-if="inv.ordered_by">{{ t('lx_report_ordered') }}<br><b>{{ inv.ordered_by }}</b></div>
            <div>{{ nm(inv) }}</div>
        </div>

        <div v-if="isLab" class="tw-paper"><table style="margin-top:22px">
            <thead><tr><th>{{ t('lx_col_value') }}</th><th>{{ t('lx_col_result') }}</th><th>{{ t('lx_col_unit') }}</th><th>{{ t('lx_col_normal') }}</th><th></th></tr></thead>
            <tbody>
                <tr v-for="r in rows" :key="r.id">
                    <td>{{ nm(r) }}</td>
                    <td dir="ltr"><b>{{ r.value }}</b></td>
                    <td dir="ltr">{{ r.unit || '' }}</td>
                    <td dir="ltr">{{ r.range }}</td>
                    <td dir="ltr"><b v-if="MARK[r.flag]">{{ MARK[r.flag] }}</b></td>
                </tr>
            </tbody>
        </table></div>

        <template v-else>
            <h4 style="margin:22px 0 6px">{{ t('lx_findings') }}</h4>
            <div style="white-space:pre-wrap">{{ inv.findings }}</div>
            <template v-if="inv.impression"><h4 style="margin:18px 0 6px">{{ t('lx_impression') }}</h4><div style="white-space:pre-wrap">{{ inv.impression }}</div></template>
        </template>

        <div v-if="inv.comment" class="small" style="margin-top:18px;white-space:pre-wrap">{{ inv.comment }}</div>
        <div class="small" style="margin-top:26px">{{ t(isLab ? 'lx_report_by_lab' : 'lx_report_by_rad') }}: <b>{{ inv.released_by }}</b> · <span dir="ltr">{{ inv.released_at }}</span></div>
        <div class="small" style="margin-top:10px;color:#52627C"><template v-if="isLab">{{ t('lx_report_flags') }} </template>{{ t('lx_report_footer') }}</div>
    </div>
</template>
