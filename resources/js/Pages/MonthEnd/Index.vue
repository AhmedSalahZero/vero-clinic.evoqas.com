<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import FieldError from '@/Components/FieldError.vue';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({
    year: Number, months: Array, selected: String, checklist: Array, can_decide: Boolean, has_auditor: Boolean, is_owner: Boolean, closing: Object, today: String,
});
const { t, nm, isAr } = useT();

const go = (over) => router.get('/month-end', { year: props.year, month: props.selected, ...over }, { preserveScroll: true, preserveState: false, replace: true });
const current = computed(() => props.months.find((m) => m.key === props.selected));
const openCount = computed(() => props.checklist.reduce((s, c) => s + c.count, 0));
const stateOf = (m) => (m.state === 'open' && !m.ended ? 'current' : m.state);
const badge = (m) => ({ closed: 'ok', open: 'warn', current: 'info', future: 'mute' }[stateOf(m)]);

const cf = useForm({ month: props.selected, acknowledge: false });
const close = () => { cf.month = props.selected; cf.post('/month-end/close', { preserveScroll: true, onSuccess: () => cf.reset('acknowledge') }); };

const reopening = ref(false);
const rf = useForm({ month: props.selected, reason: '' });
const reopen = () => { rf.month = props.selected; rf.post('/month-end/reopen', { preserveScroll: true, onSuccess: () => { reopening.value = false; rf.reset('reason'); } }); };

const yf = useForm({ year: props.year });
const closeYear = () => { yf.year = props.year; yf.post('/month-end/year/close', { preserveScroll: true }); };
const yreopening = ref(false);
const yr = useForm({ year: props.year, reason: '' });
const reopenYear = () => { yr.year = props.year; yr.post('/month-end/year/reopen', { preserveScroll: true, onSuccess: () => { yreopening.value = false; yr.reset('reason'); } }); };

// The year-end preview, in the words of the business: income and costs of the year, then the profit.
const incomeRows = computed(() => props.closing.lines.filter((l) => l.account.startsWith('4')).map((l) => ({ ...l, value: l.debit - l.credit })));
const costRows = computed(() => props.closing.lines.filter((l) => l.account.startsWith('5')).map((l) => ({ ...l, value: l.credit - l.debit })));
const monthName = (m) => new Date(2000, m - 1, 1).toLocaleString(isAr() ? 'ar' : 'en', { month: 'long' });
</script>

<template>
    <Head :title="t('me_title')" />
    <PageHeader :title="t('me_title')" :subtitle="t('me_sub')" />

    <div class="toolbar">
        <button type="button" class="btn line sm" data-test="me-prev" :aria-label="t('me_prev')" @click="go({ year: year - 1, month: undefined })">‹</button>
        <b dir="ltr" data-test="me-year" style="min-width:70px;text-align:center">{{ year }}</b>
        <button type="button" class="btn line sm" data-test="me-next" :aria-label="t('me_next')" @click="go({ year: year + 1, month: undefined })">›</button>
    </div>

    <div class="chips" style="flex-wrap:wrap;margin:12px 0" role="list">
        <button v-for="m in months" :key="m.key" type="button" class="chip" :class="{ on: m.key === selected }" :data-test="'me-month-' + m.month" :data-state="stateOf(m)" @click="go({ month: m.key })">
            {{ monthName(m.month) }} <span class="bd nodot" :class="badge(m)">{{ t('me_state_' + stateOf(m)) }}</span>
        </button>
    </div>

    <p class="note" data-test="me-rule"><Icon name="lock" size="sm" /><span>{{ t('me_rule') }}</span></p>

    <Card v-if="current" class="mt">
        <h3 data-test="me-selected" dir="ltr">{{ current.key }}</h3>
        <p v-if="current.state === 'closed'" class="mute" data-test="me-closed-by">{{ t('me_closed_by', { name: current.closed_by || '—', date: current.closed_at || '' }) }}</p>
        <p v-if="current.reopen_reason" class="mute" data-test="me-reopened-note">{{ t('me_reopened_note', { name: current.reopened_by || '—', reason: current.reopen_reason }) }}</p>

        <template v-if="current.state !== 'future'">
            <h4>{{ t('me_checklist', { month: current.key }) }}</h4>
            <p v-if="openCount === 0" class="mute" data-test="me-all-clear">{{ t('me_chk_all_clear') }}</p>
            <ul class="col" style="gap:8px;list-style:none;padding:0">
                <li v-for="c in checklist" :key="c.key" class="row" style="gap:10px" :data-test="'me-chk-' + c.key">
                    <span class="bd nodot" :class="c.count ? 'warn' : 'ok'" data-test="me-chk-count">{{ c.count }}</span>
                    <span style="flex:1">{{ t('me_chk_' + c.key) }}</span>
                    <Link v-if="c.count" :href="c.url" class="btn sm line">{{ t('me_go') }}</Link>
                </li>
            </ul>
        </template>

        <!-- who closes -->
        <p v-if="!has_auditor && is_owner" class="note" data-test="me-who-owner">{{ t('me_who_owner') }}</p>
        <p v-else-if="!can_decide" class="note" data-test="me-who-view">{{ t(has_auditor ? 'me_who_auditor' : 'me_who_view') }}</p>

        <div v-if="can_decide && current.state !== 'future'" class="mt">
            <template v-if="current.state === 'open' && current.ended">
                <label v-if="openCount > 0" class="row" style="gap:8px;margin-bottom:8px"><input v-model="cf.acknowledge" type="checkbox" data-test="me-ack"> {{ t('me_ack') }}</label>
                <button type="button" class="btn" :disabled="cf.processing" data-test="me-close" @click="close">{{ t('me_btn_close') }}</button>
            </template>
            <template v-else-if="current.state === 'closed'">
                <button v-if="!reopening" type="button" class="btn line" data-test="me-reopen-open" @click="reopening = true">{{ t('me_btn_reopen') }}</button>
                <form v-else class="toolbar" @submit.prevent="reopen">
                    <input v-model="rf.reason" class="inp" :placeholder="t('me_reopen_reason')" :aria-label="t('me_reopen_reason')" data-test="me-reopen-reason">
                    <button class="btn" type="submit" :disabled="rf.reason.trim().length < 3" data-test="me-reopen-confirm">{{ t('me_reopen_confirm') }}</button>
                    <button class="btn line" type="button" @click="reopening = false">{{ t('me_cancel') }}</button>
                </form>
            </template>
            <FieldError v-if="reopening" of="reason" />
            <p v-if="cf.errors.month || cf.errors.acknowledge || rf.errors.month" class="err" role="alert" data-test="me-error">{{ cf.errors.month || cf.errors.acknowledge || rf.errors.month }}</p>
        </div>
    </Card>

    <!-- the year -->
    <Card class="mt">
        <h3>{{ t('me_year_title') }} · <span dir="ltr">{{ year }}</span></h3>
        <p class="mute">{{ t('me_year_sub') }}</p>

        <template v-if="closing.closed">
            <p class="note" data-test="me-year-done"><Icon name="check" size="sm" /><span>{{ t('me_year_done', { year, amount: money(closing.closing.profit) }) }}</span></p>
        </template>
        <p v-else-if="closing.closing?.status === 'reopened'" class="mute" data-test="me-year-reopened">{{ t('me_year_reopen_note', { date: closing.closing.reopened_at, reason: closing.closing.reopen_reason }) }}</p>

        <template v-if="!closing.closed && closing.lines.length">
            <h4>{{ t('me_year_preview') }}</h4>
            <div class="tw"><table class="tbl dense" data-test="me-year-table"><tbody>
                <tr class="mute"><td colspan="2"><b>{{ t('me_year_income') }}</b></td></tr>
                <tr v-for="l in incomeRows" :key="l.account" data-test="me-year-income"><td>{{ nm(l) }}</td><td class="num" dir="ltr">{{ money(l.value) }}</td></tr>
                <tr class="mute"><td colspan="2"><b>{{ t('me_year_costs') }}</b></td></tr>
                <tr v-for="l in costRows" :key="l.account" data-test="me-year-cost"><td>{{ nm(l) }}</td><td class="num" dir="ltr">{{ money(l.value) }}</td></tr>
                <tr><td><b>{{ closing.profit >= 0 ? t('me_year_profit') : t('me_year_loss') }}</b> — {{ t('me_year_moves') }}</td><td class="num" dir="ltr"><b data-test="me-year-profit">{{ money(Math.abs(closing.profit)) }}</b></td></tr>
            </tbody></table></div>
        </template>
        <p v-if="!closing.closed && !closing.lines.length" class="mute" data-test="me-year-nothing">{{ t('me_year_nothing') }}</p>

        <p v-if="closing.blockers.length && !closing.closed" class="note" data-test="me-year-blocked">{{ t('me_year_blocked_' + closing.blockers[0]) }}</p>
        <p v-if="closing.open_months.length && !closing.closed" class="mute" dir="ltr" data-test="me-year-open-months">{{ t('me_open_months', { list: closing.open_months.join(', ') }) }}</p>

        <div v-if="can_decide" class="mt">
            <button v-if="closing.ready" type="button" class="btn" :disabled="yf.processing" data-test="me-year-close" @click="closeYear">{{ t('me_btn_close_year') }}</button>
            <template v-if="closing.closed">
                <button v-if="!yreopening" type="button" class="btn line" data-test="me-year-reopen-open" @click="yreopening = true">{{ t('me_btn_reopen_year') }}</button>
                <form v-else class="toolbar" @submit.prevent="reopenYear">
                    <input v-model="yr.reason" class="inp" :placeholder="t('me_reopen_reason')" :aria-label="t('me_reopen_reason')" data-test="me-year-reopen-reason">
                    <button class="btn" type="submit" :disabled="yr.reason.trim().length < 3" data-test="me-year-reopen-confirm">{{ t('me_reopen_confirm') }}</button>
                    <button class="btn line" type="button" @click="yreopening = false">{{ t('me_cancel') }}</button>
                </form>
            </template>
            <FieldError v-if="yreopening" of="reason" />
            <p v-if="yf.errors.year || yr.errors.year" class="err" role="alert" data-test="me-year-error">{{ yf.errors.year || yr.errors.year }}</p>
        </div>
    </Card>
</template>
