<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import Card from '@/Components/Card.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ accounts: Array, tabs: Array });
const { t, nm } = useT();
const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];
const of = (type) => props.accounts.filter((a) => a.type === type);
</script>

<template>
    <Head :title="t('au_tab_coa')" />
    <PageHeader :title="t('au_title')" :subtitle="t('au_sub')">
        <ExportButtons />
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="coa" />

    <div class="col" style="gap:16px">
        <Card v-for="type in TYPES" :key="type" :title="t('au_type_' + type)" acc="blue">
            <div class="tw"><table class="tbl dense"><tbody>
                <tr v-for="a in of(type)" :key="a.code" data-test="au-coa">
                    <td style="width:90px"><Link :href="`/auditor/ledger/${a.code}`" class="b" dir="ltr" style="text-align:start">{{ a.code }}</Link></td>
                    <td>{{ nm(a) }}</td>
                    <td class="mute xs" style="text-align:end">{{ a.used ? '' : t('au_unused') }}</td>
                </tr>
            </tbody></table></div>
        </Card>
    </div>
</template>
