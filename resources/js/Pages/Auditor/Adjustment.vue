<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import AuditorTabs from '@/Components/AuditorTabs.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ adjustment: Object, can_decide: Boolean, waiting_for_other: Boolean, tabs: Array, currency: String });
const { t, nm } = useT();
const page = usePage();
const badge = { approved: 'ok', pending: 'warn', rejected: 'bad' };

const approve = () => router.post(`/auditor/closing/adjustments/${props.adjustment.id}/approve`, {}, { preserveScroll: true });
const rejecting = ref(false);
const rf = useForm({ note: '' });
const reject = () => rf.post(`/auditor/closing/adjustments/${props.adjustment.id}/reject`, { preserveScroll: true, onSuccess: () => { rejecting.value = false; } });
</script>

<template>
    <Head :title="adjustment.number" />
    <PageHeader :title="adjustment.number" :subtitle="adjustment.memo">
        <Link href="/auditor/closing" class="btn line">{{ t('ce_back') }}</Link>
    </PageHeader>
    <AuditorTabs :tabs="tabs" active="closing" />

    <p><span class="bd nodot" :class="badge[adjustment.status]" data-test="ce-status">{{ t('ce_status_' + adjustment.status) }}</span>
        <span class="mute"> · <span dir="ltr">{{ adjustment.date }}</span> · {{ adjustment.by }}</span></p>
    <p v-if="adjustment.decided_by" class="mute" data-test="ce-decided">{{ t('ce_decided', { name: adjustment.decided_by, date: adjustment.decided_at }) }}<span v-if="adjustment.note"> — {{ adjustment.note }}</span></p>

    <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('ce_f_account') }}</th><th class="num">{{ t('ce_f_debit') }}</th><th class="num">{{ t('ce_f_credit') }}</th></tr></thead><tbody>
        <tr v-for="l in adjustment.lines" :key="l.code" data-test="ce-line"><td dir="ltr">{{ l.code }} · {{ nm(l) }}</td><td class="num" dir="ltr">{{ l.debit ? money(l.debit) : '' }}</td><td class="num" dir="ltr">{{ l.credit ? money(l.credit) : '' }}</td></tr>
    </tbody></table></div>

    <h3 class="mt">{{ t('ce_files') }}</h3>
    <ul><li v-for="f in adjustment.files" :key="f.id" data-test="ce-file"><a :href="`/auditor/closing/files/${f.id}`">{{ f.name }}</a></li></ul>

    <p v-if="waiting_for_other" class="note" data-test="ce-waiting">{{ t('ce_waiting') }}</p>
    <Link v-if="adjustment.entry_id" :href="`/auditor/journal/${adjustment.entry_id}`" class="btn line" data-test="ce-entry">{{ t('ce_open_entry') }}</Link>

    <div v-if="can_decide" class="mt">
        <button type="button" class="btn" data-test="ce-approve" @click="approve">{{ t('ce_approve') }}</button>
        <button v-if="!rejecting" type="button" class="btn line" data-test="ce-reject-open" @click="rejecting = true">{{ t('ce_reject') }}</button>
        <form v-else class="toolbar mt" @submit.prevent="reject">
            <input v-model="rf.note" class="inp" :placeholder="t('ce_reject_note')" :aria-label="t('ce_reject_note')" data-test="ce-reject-note">
            <button class="btn" type="submit" :disabled="rf.note.trim().length < 3" data-test="ce-reject-confirm">{{ t('ce_reject_confirm') }}</button>
        </form>
        <FieldError of="note" />
        <p v-if="page.props.errors?.decision" class="err" role="alert" data-test="ce-error">{{ page.props.errors.decision }}</p>
    </div>
</template>
