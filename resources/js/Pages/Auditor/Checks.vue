<script setup>
import { Head } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ report: Object, tabs: Array, currency: String, today: String });
const { t } = useT();
const compares = (c) => c.other !== null;
</script>

<template>
    <Head :title="t('au_tab_bookscheck')" />
    <PageHeader :title="t('au_ck_title')" :subtitle="t('au_ck_sub')" />
    <AuditorTabs :tabs="tabs" active="bookscheck" />

    <div class="note" :class="report.all_ok ? '' : 'bad'" role="status" data-test="au-ck-summary"><Icon :name="report.all_ok ? 'check' : 'alert'" size="sm" /><span>{{ report.all_ok ? t('au_ck_all_ok') : t('au_ck_some_bad') }} <span class="mute">{{ t('au_ck_checked') }}</span></span></div>

    <div class="col mt" style="gap:12px">
        <Card v-for="c in report.checks" :key="c.key" :acc="c.ok ? 'green' : 'red'">
            <div class="row" style="gap:12px;align-items:flex-start" :data-test="'au-ck-' + c.key">
                <div style="flex:1"><b>{{ t('au_ck_' + c.key) }}</b>
                    <dl v-if="compares(c)" class="kv mt">
                        <dt>{{ t('au_ck_ledger') }}</dt><dd dir="ltr">{{ money(c.ledger) }} {{ currency }}</dd>
                        <dt>{{ t('au_ck_other') }}</dt><dd dir="ltr">{{ money(c.other) }} {{ currency }}</dd>
                        <dt>{{ t('au_ck_diff') }}</dt><dd dir="ltr"><b :class="{ neg: !c.ok }">{{ money(c.difference) }} {{ currency }}</b></dd>
                    </dl>
                    <p v-else-if="!c.ok" class="mt neg">{{ t('au_ck_count', { n: c.count }) }}</p></div>
                <span class="bd nodot" :class="c.ok ? 'ok' : 'bad'" data-test="au-ck-status">{{ c.ok ? t('au_ck_ok') : t('au_ck_bad') }}</span>
            </div>
        </Card>
    </div>

    <Card v-if="report.pending.length" :title="t('au_ck_pending_title')" acc="amber" class="mt">
        <ul class="mute" style="margin:0;padding-inline-start:18px"><li v-for="k in report.pending" :key="k" data-test="au-ck-pending">{{ t('au_pk_' + k) }}</li></ul>
    </Card>
</template>
