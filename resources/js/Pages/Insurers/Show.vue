<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ insurer: Object, contracts: Array, currency: String });
const { t, nm } = useT();

const badge = (s) => ({ active: 'ok', upcoming: 'info', expired: 'mute', switched_off: 'mute' }[s] ?? 'mute');
const toggle = () => router.patch(`/insurers/${props.insurer.id}/toggle-active`, { on: !props.insurer.is_active }, { preserveScroll: true });
const hasActive = () => props.contracts.some((c) => c.state === 'active');
</script>

<template>
    <Head :title="nm(insurer)" />
    <PageHeader :title="nm(insurer)" :subtitle="t('ins_type_' + insurer.type)">
        <Link href="/insurers" class="btn ghost">{{ t('ins_back') }}</Link>
        <Link :href="`/insurers/${insurer.id}/edit`" class="btn line"><Icon name="edit" size="sm" />{{ t('edit') }}</Link>
        <button type="button" class="btn line" @click="toggle">{{ insurer.is_active ? t('sv_switch_off') : t('sv_switch_on') }}</button>
        <Link :href="`/insurers/${insurer.id}/contracts/create`" class="btn"><Icon name="plus" size="sm" />{{ t('ins_contract_new') }}</Link>
    </PageHeader>

    <div v-if="!hasActive()" class="note" role="status"><Icon name="alert" size="sm" /><span>{{ t('ins_contract_none') }}</span></div>

    <div class="grid g-21">
        <Card :title="t('ins_contracts')" acc="blue" pad0>
            <div class="tw" style="border:0;box-shadow:none">
                <table class="tbl">
                    <thead><tr><th>{{ t('ins_cf_name') }}</th><th>{{ t('ins_c_period') }}</th><th class="num">{{ t('ins_c_copay') }}</th><th>{{ t('ins_c_lines') }}</th><th>{{ t('status') }}</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="c in contracts" :key="c.id">
                            <td><b>{{ c.name }}</b><div class="xs mute">{{ c.unlisted_covered ? t('ins_unlisted_yes') : t('ins_unlisted_no') }}</div></td>
                            <td dir="ltr" style="text-align:start;white-space:nowrap">{{ c.starts_on }} → {{ c.ends_on ?? t('ins_c_open_ended') }}</td>
                            <td class="num" dir="ltr">{{ c.copay }}%</td>
                            <td>{{ t('ins_c_lines_n', { n: c.lines }) }}</td>
                            <td><span class="bd" :class="badge(c.state)">{{ t('ins_c_state_' + c.state) }}</span></td>
                            <td class="num"><Link :href="`/contracts/${c.id}/edit`" class="btn line sm">{{ t('edit') }}</Link></td>
                        </tr>
                        <tr v-if="!contracts.length"><td colspan="6" class="mute" style="text-align:center;padding:28px">{{ t('ins_contract_none') }}</td></tr>
                    </tbody>
                </table>
            </div>
        </Card>

        <div class="col" style="gap:16px">
            <Card :title="t('ins_details')" acc="teal">
                <dl class="kv">
                    <dt>{{ t('ins_credit_terms') }}</dt><dd>{{ t('ins_days', { n: insurer.credit_terms_days }) }}</dd>
                    <dt>{{ t('ins_credit_limit') }}</dt><dd dir="ltr">{{ insurer.credit_limit === null ? t('ins_no_limit') : money(insurer.credit_limit) + ' ' + currency }}</dd>
                    <dt>{{ t('ins_patients') }}</dt><dd>{{ insurer.patients }}</dd>
                    <template v-if="insurer.tax_number"><dt>{{ t('ins_l_tax') }}</dt><dd dir="ltr">{{ insurer.tax_number }}</dd></template>
                    <template v-if="insurer.contact_name"><dt>{{ t('ins_l_contact') }}</dt><dd>{{ insurer.contact_name }}</dd></template>
                    <template v-if="insurer.phone"><dt>{{ t('ins_l_phone') }}</dt><dd dir="ltr">{{ insurer.phone }}</dd></template>
                    <template v-if="insurer.email"><dt>{{ t('ins_l_email') }}</dt><dd dir="ltr">{{ insurer.email }}</dd></template>
                </dl>
                <div v-if="insurer.notes" class="small mute mt">{{ insurer.notes }}</div>
            </Card>
        </div>
    </div>
</template>
