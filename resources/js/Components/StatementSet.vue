<script setup>
import { computed } from 'vue';
import StatementTable from '@/Components/StatementTable.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';
import { balanceRows, cashRows, incomeRows } from '@/lib/statements';

const props = defineProps({ pack: Object, tab: { type: String, default: 'all' }, trace: Boolean });
const { t, nm } = useT();

const show = (k) => props.tab === 'all' || props.tab === k;
const pl = computed(() => incomeRows(props.pack, t, nm));
const bs = computed(() => balanceRows(props.pack, t, nm));
const cf = computed(() => cashRows(props.pack, t, nm));
const cmp = computed(() => !!props.pack.compare && !!props.pack.income.prior);
const b = computed(() => props.pack.balance.current);
const c = computed(() => props.pack.cash);
const period = computed(() => ({ from: props.pack.period.from, to: props.pack.period.to }));
const plDays = computed(() => ({ ...period.value, ...(props.pack.branch ? { branch: props.pack.branch.id } : {}) }));
const bsDays = computed(() => ({ from: `${b.value.as_of.slice(0, 4)}-01-01`, to: b.value.as_of }));
</script>

<template>
    <section v-if="show('pl')" class="st-sheet" data-test="st-pl">
        <h2>{{ t('st_tab_pl') }}</h2>
        <p class="mute st-per"><span dir="ltr">{{ pack.period.from }} → {{ pack.period.to }}</span><template v-if="cmp"> · {{ t('st_last_year_label') }}: <span dir="ltr">{{ pack.income.prior_period.from }} → {{ pack.income.prior_period.to }}</span></template></p>
        <StatementTable :rows="pl" :compare="cmp" :trace="trace" :days="plDays" prefix="st-pl" :item-label="t('st_col_item')" :amount-label="t('st_col_amount')" :prior-label="t('st_col_last_year')" />
        <p v-if="pack.branch" class="mute" data-test="st-no-branch-note">{{ t('st_no_branch_note') }}</p>
    </section>

    <section v-if="show('bs')" class="st-sheet" data-test="st-bs">
        <h2>{{ t('st_tab_bs') }}</h2>
        <p class="mute st-per">{{ t('st_as_of') }} <span dir="ltr">{{ b.as_of }}</span><template v-if="cmp"> · {{ t('st_col_prev_year_end') }}: <span dir="ltr">{{ pack.balance.prior_as_of }}</span></template></p>
        <StatementTable :rows="bs" :compare="cmp" :trace="trace" :days="bsDays" prefix="st-bs" :item-label="t('st_col_item')" :amount-label="t('st_col_amount')" :prior-label="t('st_col_prev_year_end')" />
        <p><span class="bd nodot" :class="b.balanced ? 'ok' : 'bad'" data-test="st-bs-status">{{ b.balanced ? t('st_balanced') : t('st_not_balanced', { n: money(Math.abs(b.difference)) }) }}</span></p>
    </section>

    <section v-if="show('cf')" class="st-sheet" data-test="st-cf">
        <h2>{{ t('st_tab_cf') }}</h2>
        <p class="mute st-per"><span dir="ltr">{{ pack.period.from }} → {{ pack.period.to }}</span></p>
        <StatementTable :rows="cf" :trace="trace" :days="period" prefix="st-cf" :item-label="t('st_col_item')" :amount-label="t('st_col_amount')" />
        <p><span class="bd nodot" :class="c.reconciles ? 'ok' : 'bad'" data-test="st-cf-status">{{ c.reconciles ? t('st_cf_ok') : t('st_cf_bad', { n: money(Math.abs(c.difference)) }) }}</span></p>
    </section>
</template>

<style scoped>
.st-sheet { margin-bottom: 28px; }
.st-sheet h2 { margin: 0 0 2px; }
.st-per { margin: 0 0 10px; font-size: .9em; }
</style>
