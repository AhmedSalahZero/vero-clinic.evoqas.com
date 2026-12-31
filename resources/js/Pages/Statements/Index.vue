<script setup>
import { reactive, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import StatementSet from '@/Components/StatementSet.vue';
import { useT } from '@/composables/useT';
import { periodRange } from '@/lib/statements';

const props = defineProps({ pack: Object, filters: Object, branch_list: Array, can_trace: Boolean, today: String, too_long: Boolean });
const { t, nm } = useT();

const f = reactive({ from: props.filters.from, to: props.filters.to, branch: props.filters.branch, compare: props.filters.compare, tab: props.filters.tab });
// the days really shown can be fewer than the days asked for
watch(() => props.filters, (n) => { f.from = n.from; f.to = n.to; });
const go = (over = {}) => {
    Object.assign(f, over);
    router.get('/statements', { from: f.from, to: f.to, branch: f.branch || undefined, compare: f.compare ? 1 : 0, tab: f.tab }, { preserveScroll: true, preserveState: true, replace: true });
};
const preset = (k) => go(periodRange(k, props.today));
const tabs = [['pl', 'st_tab_pl'], ['bs', 'st_tab_bs'], ['cf', 'st_tab_cf']];
const issueHref = () => `/statements/issue?from=${f.from}&to=${f.to}`;
</script>

<template>
    <Head :title="t('st_title')" />
    <PageHeader :title="t('st_title')" :subtitle="t('st_sub')">
        <Link :href="issueHref()" class="btn" data-test="st-issue"><Icon name="book" size="sm" />{{ t('st_issue') }}</Link>
    </PageHeader>

    <div class="chips" style="margin-bottom:10px">
        <button v-for="k in ['month', 'last_month', 'quarter', 'year', 'last_year']" :key="k" type="button" class="chip" :data-test="'st-preset-' + k" @click="preset(k)">{{ t('st_p_' + k) }}</button>
    </div>
    <form class="toolbar" @submit.prevent="go()">
        <div class="fld"><label>{{ t('st_from') }}</label><input v-model="f.from" class="inp" type="date" dir="ltr" data-test="st-from"></div>
        <div class="fld"><label>{{ t('st_to') }}</label><input v-model="f.to" class="inp" type="date" dir="ltr" data-test="st-to"></div>
        <div v-if="branch_list.length > 1" class="fld"><label>{{ t('st_branch') }}</label>
            <select v-model="f.branch" class="inp" data-test="st-branch"><option value="">{{ t('st_all_branches') }}</option><option v-for="b in branch_list" :key="b.id" :value="b.id">{{ nm(b) }}</option></select>
        </div>
        <div class="fld"><label>{{ t('st_compare') }}</label><button type="button" class="sw" :class="{ on: f.compare }" role="switch" :aria-checked="f.compare" :aria-label="t('st_compare')" data-test="st-compare" @click="f.compare = !f.compare"></button></div>
        <button class="btn" type="submit" data-test="st-apply">{{ t('st_apply') }}</button>
    </form>

    <div class="chips" style="margin:12px 0"><button v-for="[k, key] in tabs" :key="k" type="button" class="chip" :class="{ on: f.tab === k }" :data-test="'st-tab-' + k" @click="go({ tab: k })">{{ t(key) }}</button></div>

    <p v-if="too_long" class="note" role="status" data-test="st-too-long">{{ t('st_too_long') }}</p>
    <p v-if="!pack.is_final" class="note" data-test="st-draft-note">{{ t('st_draft') }} — {{ t('st_draft_note') }}</p>
    <p v-if="branch_list.length > 1 && f.branch && f.tab !== 'pl'" class="mute" data-test="st-branch-note">{{ t('st_branch_note') }}</p>

    <StatementSet :pack="pack" :tab="f.tab" :trace="can_trace" />
</template>
