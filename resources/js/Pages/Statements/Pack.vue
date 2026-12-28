<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import StatementSet from '@/Components/StatementSet.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ issue: Object, pack: Object, currency: String });
const { t, nm } = useT();
const print = () => window.print();
</script>

<template>
    <Head :title="issue.number" />
    <PageHeader :title="issue.number" :subtitle="t('st_cover')">
        <Link href="/statements/issue" class="btn line no-print" data-test="st-back">{{ t('st_back') }}</Link>
        <a :href="`/statements/issued/${issue.id}/excel`" class="btn line no-print" data-test="st-excel">{{ t('st_excel') }}</a>
        <button type="button" class="btn no-print" data-test="st-print" @click="print">{{ t('st_print') }}</button>
    </PageHeader>

    <article class="pack" :class="{ draft: issue.is_draft }" data-test="st-pack">
        <div v-if="issue.is_draft" class="stamp" data-test="st-stamp">{{ t('st_draft') }}</div>

        <section class="cover">
            <h1>{{ issue.company }}</h1>
            <h2>{{ t('st_cover') }}</h2>
            <p v-if="issue.is_draft" class="note" data-test="st-draft-note">{{ t('st_draft') }} — {{ t('st_draft_note') }}</p>
            <dl>
                <dt>{{ t('st_period') }}</dt><dd dir="ltr">{{ pack.period.from }} → {{ pack.period.to }}</dd>
                <dt>{{ t('st_branch') }}</dt><dd>{{ pack.branch ? nm(pack.branch) : t('st_all_branches') }}</dd>
                <dt>{{ t('st_number') }}</dt><dd dir="ltr">{{ issue.number }}</dd>
                <dt>{{ t('st_prepared_by') }}</dt><dd>{{ issue.prepared_by }}</dd>
                <dt>{{ t('st_issued_on') }}</dt><dd dir="ltr">{{ issue.issued_on }}</dd>
                <dt>{{ t('st_currency') }}</dt><dd>{{ currency }}</dd>
                <dt>{{ t('st_status') }}</dt><dd data-test="st-status">{{ issue.is_draft ? t('st_draft') : t('st_final') }}</dd>
            </dl>
            <h3>{{ t('st_basis_title') }}</h3>
            <p>{{ t('st_basis_text', { currency }) }}</p>
            <p class="mute">{{ t('st_branch_note') }}</p>
        </section>

        <div class="page-break"></div>
        <StatementSet :pack="pack" tab="all" :trace="false" />
    </article>
</template>

<style scoped>
.pack { position: relative; background: var(--card, #fff); border: 1px solid var(--line, #ddd); border-radius: 12px; padding: 28px; }
.cover dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 22px; margin: 18px 0; }
.cover dt { color: var(--mute, #777); }
.cover dd { margin: 0; font-weight: 600; }
.stamp { position: absolute; inset-inline-end: 24px; top: 24px; border: 3px solid #c0392b; color: #c0392b; padding: 4px 16px; font-weight: 800; letter-spacing: .15em; transform: rotate(-6deg); border-radius: 6px; opacity: .85; }
.page-break { height: 12px; }
@media print {
    .pack { border: 0; padding: 0; }
    .page-break { break-after: page; height: 0; }
    :deep(.st-sheet) { break-inside: avoid; break-after: page; }
}
</style>
