<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Tile from '@/Components/Tile.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';
import { money } from '@/lib/format';

// Doctors & commissions: who earned what, what we owe each doctor, and how each is paid.
const props = defineProps({ tab: String, doctors: Array, tiles: Object, recent: Array, currency: String, can_manage: Boolean });
const { t, nm, pn } = useT();

const [cur, openTab] = useTab(['st', 'ct'], props.tab);
const run = () => router.post('/doctors/run', {}, { preserveScroll: true });

const terms = (c) => {
    if (!c) return [t('dc_no_terms')];
    const out = [];
    if (c.percent !== null) out.push(t('dc_terms_percent', { p: c.percent }));
    if (c.fees_count) out.push(t('dc_terms_fees', { n: c.fees_count }));
    if (c.fixed_monthly) out.push(t(c.in_payroll ? 'dc_terms_fixed' : 'dc_terms_fixed_only', { amount: money(c.fixed_monthly) }));
    return out.length ? out : [t('dc_no_terms')];
};
const spec = (d) => (d.specialty ? nm(d, 'specialty') : '');
</script>

<template>
    <Head :title="t('dc_title')" />
    <PageHeader :title="t('dc_title')" :subtitle="t('dc_sub')">
        <button v-if="can_manage" type="button" class="btn" data-act="run" :title="t('dc_run_hint')" @click="run"><Icon name="refresh" size="sm" />{{ t('dc_run') }}</button>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('dc_t_month')" :value="money(tiles.earned_month)" icon="briefcase" color="violet" :note="currency" />
        <Tile :label="t('dc_t_owe')" :value="money(tiles.we_owe)" icon="wallet" color="amber" :note="currency" />
        <Tile :label="t('dc_t_waiting')" :value="money(tiles.waiting)" icon="clock" color="teal" :note="currency" />
        <Tile :label="t('dc_t_top')" :value="tiles.top ? tiles.top.name : '—'" icon="star" color="green" :note="tiles.top ? `${money(tiles.top.amount)} ${currency}` : ''" />
    </div>

    <div class="tabs">
        <button type="button" :class="{ on: cur === 'st' }" data-tab="st" @click="openTab('st')">{{ t('dc_tab_st') }}</button>
        <button type="button" :class="{ on: cur === 'ct' }" data-tab="ct" @click="openTab('ct')">{{ t('dc_tab_ct') }}</button>
    </div>

    <template v-if="cur === 'st'">
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('dc_col_doctor') }}</th><th class="num">{{ t('dc_col_earned') }}</th><th class="num">{{ t('dc_col_paid') }}</th><th class="num">{{ t('dc_col_owe') }}</th><th class="num">{{ t('dc_col_waiting') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="d in doctors" :key="d.id" data-doctor>
                        <td><Person :name="pn(d)" :idx="d.id"><template #sub>{{ spec(d) }}</template></Person></td>
                        <td class="num" dir="ltr">{{ money(d.earned) }}</td>
                        <td class="num" dir="ltr">{{ money(d.paid) }}</td>
                        <td class="num" dir="ltr"><b :class="{ neg: d.balance < 0 }">{{ money(d.balance) }}</b></td>
                        <td class="num" dir="ltr"><span :class="{ neg: d.waiting < 0 }">{{ money(d.waiting) }}</span></td>
                        <td class="num"><Link :href="`/doctors/${d.id}`" class="btn soft sm">{{ t('dc_open') }}</Link></td>
                    </tr>
                    <tr v-if="!doctors.length"><td colspan="6" class="mute" style="text-align:center;padding:32px">{{ t('dc_no_terms') }}</td></tr>
                </tbody>
            </table>
        </div>

        <Card :title="t('dc_recent')" acc="blue" pad0 style="margin-top:16px">
            <div class="tw"><table class="tbl">
                <thead><tr><th>{{ t('dc_col_statement') }}</th><th>{{ t('dc_col_doctor') }}</th><th>{{ t('dc_col_upto') }}</th><th class="num">{{ t('dc_col_total') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="s in recent" :key="s.id" data-statement>
                        <td><Link :href="`/commissions/${s.id}`" class="b" dir="ltr">{{ s.number }}</Link></td>
                        <td>{{ s.doctor.name }}</td>
                        <td dir="ltr">{{ s.period_end }}</td>
                        <td class="num" dir="ltr">{{ money(s.total) }}</td>
                        <td><span class="bd nodot" :class="s.status === 'accrued' ? 'ok' : 'mute'">{{ t('dc_status_' + s.status) }}</span></td>
                    </tr>
                    <tr v-if="!recent.length"><td colspan="5" class="mute" style="text-align:center;padding:24px">{{ t('dc_none') }}</td></tr>
                </tbody>
            </table></div>
        </Card>
    </template>

    <div v-else class="tw">
        <table class="tbl">
            <thead><tr><th>{{ t('dc_col_doctor') }}</th><th>{{ t('dc_col_terms') }}</th><th>{{ t('dc_col_since') }}</th><th></th></tr></thead>
            <tbody>
                <tr v-for="d in doctors" :key="d.id" data-terms>
                    <td><Person :name="pn(d)" :idx="d.id"><template #sub>{{ spec(d) }}</template></Person></td>
                    <td><div v-for="line in terms(d.contract)" :key="line">{{ line }}</div></td>
                    <td dir="ltr">{{ d.contract?.starts_on ?? '—' }}</td>
                    <td class="num"><Link :href="`/doctors/${d.id}`" class="btn line sm">{{ can_manage ? t('edit') : t('dc_open') }}</Link></td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
