<script setup>
import { ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ entry: Object, tabs: Array, currency: String });
const { t, nm } = useT();
const page = usePage();
const errors = () => page.props.errors ?? {};

const reversing = ref(false);
const reason = ref('');
const doReverse = () => { if (reason.value.trim()) router.post(`/auditor/journal/${props.entry.id}/reverse`, { reason: reason.value }, { preserveScroll: true }); };
const total = (k) => props.entry.lines.reduce((a, l) => a + l[k], 0);
const partyName = (p) => (p ? nm(p) : null);
</script>

<template>
    <Head :title="entry.number" />
    <PageHeader :title="entry.number" :subtitle="entry.memo">
        <Link href="/auditor/journal" class="btn line">{{ t('au_back_journal') }}</Link>
        <button v-if="entry.can_reverse" type="button" class="btn red" data-test="au-reverse" @click="reversing = true">{{ t('au_reverse') }}</button>
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="journal" />

    <div class="grid g-21">
        <div class="col" style="gap:16px;min-width:0">
            <Card acc="blue">
                <div class="tw"><table class="tbl dense">
                    <thead><tr><th>{{ t('au_col_account') }}</th><th class="num">{{ t('au_col_debit') }}</th><th class="num">{{ t('au_col_credit') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="(l, i) in entry.lines" :key="i" data-test="au-line">
                            <td><Link :href="`/auditor/ledger/${l.code}`" class="b" dir="ltr">{{ l.code }}</Link> {{ nm(l) }}</td>
                            <td class="num" dir="ltr">{{ l.debit ? money(l.debit) : '' }}</td><td class="num" dir="ltr">{{ l.credit ? money(l.credit) : '' }}</td>
                        </tr>
                        <tr><td><b>{{ t('au_total') }}</b></td><td class="num" dir="ltr"><b>{{ money(total('debit')) }}</b></td><td class="num" dir="ltr"><b>{{ money(total('credit')) }}</b></td></tr>
                    </tbody>
                </table></div>
                <p class="mt"><span class="bd nodot" :class="entry.balanced ? 'ok' : 'bad'" data-test="au-balanced">{{ entry.balanced ? t('au_balanced') : t('au_unbalanced') }}</span></p>
            </Card>
        </div>
        <div class="col sticky" style="gap:16px">
            <Card acc="teal">
                <dl class="kv">
                    <dt>{{ t('au_col_date') }}</dt><dd dir="ltr">{{ entry.date }}</dd>
                    <dt>{{ t('au_col_source') }}</dt>
                    <dd>{{ t('au_kind_' + entry.source.kind) }}<template v-if="entry.source.number"> <span dir="ltr">{{ entry.source.number }}</span></template>
                        <template v-if="partyName(entry.source.party)"> · {{ partyName(entry.source.party) }}</template></dd>
                    <template v-if="entry.branch"><dt>{{ t('au_branch') }}</dt><dd>{{ nm(entry.branch) }}</dd></template>
                    <template v-if="entry.by"><dt>{{ t('au_by') }}</dt><dd>{{ entry.by }}</dd></template>
                    <dt>{{ t('au_at') }}</dt><dd dir="ltr">{{ entry.created_at }}</dd>
                    <template v-if="entry.reverses"><dt>{{ t('au_reverses') }}</dt><dd><Link :href="`/auditor/journal/${entry.reverses.id}`" class="b" dir="ltr">{{ entry.reverses.number }}</Link></dd></template>
                    <template v-if="entry.reason"><dt>{{ t('au_reason') }}</dt><dd>{{ entry.reason }}</dd></template>
                    <template v-if="entry.reversed_by"><dt>{{ t('au_reversed_by') }}</dt><dd><Link :href="`/auditor/journal/${entry.reversed_by.id}`" class="b" dir="ltr">{{ entry.reversed_by.number }}</Link> <span class="xs mute" dir="ltr">{{ entry.reversed_by.date }}</span></dd></template>
                </dl>
                <Link v-if="entry.source.url" :href="entry.source.url" class="btn line" style="width:100%;margin-top:16px"><Icon name="folder" size="sm" />{{ t('au_open_doc') }}</Link>
                <p v-else-if="entry.source.kind === 'manual'" class="mute xs mt">{{ t('au_manual_note') }}</p>
                <p v-if="entry.source.kind !== 'manual' && !entry.reverses && !entry.reversed_by" class="mute xs mt">{{ t('au_undo_from_doc') }}</p>
            </Card>
        </div>
    </div>

    <Modal v-if="reversing" class="no-print" @close="reversing = false">
        <form class="mdl" @submit.prevent="doReverse" novalidate>
            <div class="mh"><h3>{{ t('au_reverse_title', { number: entry.number }) }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="reversing = false"><Icon name="x" /></button></div>
            <div class="mc"><p class="mute mb">{{ t('au_reverse_text') }}</p><div class="fld"><label>{{ t('au_reverse_reason') }}</label><input v-model="reason" class="inp" required data-test="au-reason"></div>
                <div v-if="errors().reason" class="err" data-test="au-reverse-error">{{ errors().reason }}</div></div>
            <div class="mf"><button class="btn line" type="button" @click="reversing = false">{{ t('cancel') }}</button><button class="btn red" type="submit" :disabled="!reason.trim()" data-test="au-reverse-confirm">{{ t('au_reverse_confirm') }}</button></div>
        </form>
    </Modal>
</template>
