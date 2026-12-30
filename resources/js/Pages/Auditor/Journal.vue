<script setup>
import ExportButtons from '@/Components/ExportButtons.vue';
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ entries: Object, filters: Object, kinds: Array, tabs: Array, currency: String });
const { t } = useT();
const f = reactive({ ...props.filters });
const apply = () => router.get('/auditor/journal', { from: f.from || undefined, to: f.to || undefined, q: f.q || undefined, kind: f.kind || undefined }, { preserveScroll: true, preserveState: true, replace: true });
</script>

<template>
    <Head :title="t('au_tab_journal')" />
    <PageHeader :title="t('au_title')" :subtitle="t('au_sub')">
        <ExportButtons list="entries" />
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="journal" />

    <form class="toolbar" @submit.prevent="apply">
        <div class="fld"><label>{{ t('au_from') }}</label><input v-model="f.from" class="inp" type="date" dir="ltr" data-test="au-from"></div>
        <div class="fld"><label>{{ t('au_to') }}</label><input v-model="f.to" class="inp" type="date" dir="ltr" data-test="au-to"></div>
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('au_search')" :aria-label="t('au_search')" data-test="au-q"></div>
        <select v-model="f.kind" class="inp" :aria-label="t('au_kind_all')" data-test="au-kind"><option value="">{{ t('au_kind_all') }}</option><option v-for="k in kinds" :key="k" :value="k">{{ t('au_kind_' + k) }}</option></select>
        <button class="btn" type="submit">{{ t('au_apply') }}</button>
    </form>

    <div class="tw">
        <table class="tbl">
            <thead><tr><th>{{ t('au_col_no') }}</th><th>{{ t('au_col_date') }}</th><th>{{ t('au_col_note') }}</th><th>{{ t('au_col_source') }}</th><th class="num">{{ t('au_col_amount') }}</th></tr></thead>
            <tbody>
                <tr v-for="e in entries.data" :key="e.id" class="rowlink" data-test="au-entry" @click="router.visit(`/auditor/journal/${e.id}`)">
                    <td><Link :href="`/auditor/journal/${e.id}`" class="b" dir="ltr" @click.stop>{{ e.number }}</Link></td>
                    <td dir="ltr">{{ e.date }}</td>
                    <td>{{ e.memo }}
                        <span v-if="e.is_reversal" class="bd warn nodot" style="margin-inline-start:6px">{{ t('au_badge_reversal') }}</span>
                        <span v-if="e.reversed" class="bd mute nodot" style="margin-inline-start:6px">{{ t('au_badge_reversed') }}</span>
                        <span v-if="e.opening" class="bd info nodot" style="margin-inline-start:6px">{{ t('au_badge_opening') }}</span></td>
                    <td>{{ t('au_kind_' + e.kind) }}</td>
                    <td class="num" dir="ltr">{{ money(e.total) }} <span class="xs mute">{{ currency }}</span></td>
                </tr>
                <tr v-if="!entries.data.length"><td colspan="5" class="mute" style="text-align:center;padding:32px">{{ t('au_none') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="entries" />
    </div>
</template>
