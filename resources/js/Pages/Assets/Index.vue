<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import Tile from '@/Components/Tile.vue';
import { useT } from '@/composables/useT';
import { useTab } from '@/composables/useTab';
import { money } from '@/lib/format';

// Fixed assets: the register, and depreciation run for you each month.
const props = defineProps({ assets: Object, filters: Object, tiles: Object, agreement: Object, month: String, preview: Object, runs: Array, latest_run: Number, financing: Object, tab: String, currency: String, this_month: String, can_depreciate: { type: Boolean, default: true } });   // depreciation charges every branch at once
const { t, nm } = useT();

const [cur, openTab] = useTab(['register', ...(props.can_depreciate ? ['depreciation'] : []), 'financing'], props.tab);
const f = reactive({ q: props.filters.q, status: props.filters.status });
let timer;
const refresh = () => router.get('/assets', { q: f.q || undefined, status: f.status === 'active' ? undefined : f.status }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pickStatus = (s) => { f.status = s; refresh(); };

const month = ref(props.month);
const showMonth = () => router.get('/assets', { tab: 'depreciation', month: month.value }, { preserveScroll: true, preserveState: true, replace: true });
const run = () => router.post('/assets/depreciation', { month: month.value }, { preserveScroll: true });

const cancelling = ref(false);
const reason = ref('');
const askCancel = () => { cancelling.value = !cancelling.value; reason.value = ''; };
const cancelRun = (r) => router.post(`/assets/depreciation/${r.id}/cancel`, { reason: reason.value }, { preserveScroll: true, onSuccess: () => { cancelling.value = false; reason.value = ''; } });

const agrees = () => Object.values(props.agreement).every((r) => Math.abs(r.difference) < 0.005);
const years = (a) => t('fa_years', { n: a.life_years });
</script>

<template>
    <Head :title="t('fa_title')" />
    <PageHeader :title="t('fa_title')" :subtitle="t('fa_sub')">
        <Link href="/assets/create" class="btn" data-act="new"><Icon name="plus" size="sm" />{{ t('fa_new') }}</Link>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('fa_t_cost')" :value="money(tiles.cost)" icon="building" color="blue" :note="currency" />
        <Tile :label="t('fa_t_acc')" :value="money(tiles.accumulated)" icon="clock" color="amber" :note="currency" />
        <Tile :label="t('fa_t_book')" :value="money(tiles.book)" icon="wallet" color="green" :note="currency" />
        <Tile :label="t('fa_t_monthly')" :value="money(tiles.monthly)" icon="refresh" color="violet" :note="currency" />
    </div>

    <div class="tabs">
        <button type="button" :class="{ on: cur === 'register' }" data-tab="register" @click="openTab('register')">{{ t('fa_tab_register') }}</button>
        <button v-if="can_depreciate" type="button" :class="{ on: cur === 'depreciation' }" data-tab="depreciation" @click="openTab('depreciation')">{{ t('fa_tab_dep') }}<span v-if="preview.rows.length" class="cnt hot" style="margin-inline-start:6px">{{ preview.rows.length }}</span></button>
        <button type="button" :class="{ on: cur === 'financing' }" data-tab="financing" @click="openTab('financing')">{{ t('fa_tab_fin') }}</button>
    </div>

    <template v-if="cur === 'register'">
        <div class="toolbar">
            <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('fa_search')" :aria-label="t('fa_search')" @input="typing"></div>
            <div class="chips"><button v-for="s in ['active', 'disposed', 'all']" :key="s" type="button" class="chip" :class="{ on: f.status === s }" :data-status="s" @click="pickStatus(s)">{{ t('fa_s_' + s) }}</button></div>
        </div>
        <div class="tw">
            <table class="tbl">
                <thead><tr><th>{{ t('fa_col_asset') }}</th><th>{{ t('fa_col_branch') }}</th><th class="num">{{ t('fa_col_life') }}</th><th class="num">{{ t('fa_col_cost') }}</th><th class="num">{{ t('fa_col_acc') }}</th><th class="num">{{ t('fa_col_book') }}</th><th class="num">{{ t('fa_col_monthly') }}</th></tr></thead>
                <tbody>
                    <tr v-for="a in assets.data" :key="a.id" data-asset :class="{ 'is-off': a.status === 'disposed' }">
                        <td><Link :href="`/assets/${a.id}`" class="b">{{ nm(a) }}</Link><div class="xs mute"><span dir="ltr">{{ a.code }}</span> · {{ t('fa_cat_' + a.category) }} · <span dir="ltr">{{ a.purchase_date }}</span>
                            <span v-if="a.status === 'disposed'" class="bd mute nodot" style="margin-inline-start:6px">{{ t('fa_status_disposed') }}</span></div></td>
                        <td>{{ a.branch ? nm(a.branch) : t('fa_shared') }}</td>
                        <td class="num">{{ years(a) }}</td>
                        <td class="num" dir="ltr">{{ money(a.cost) }}</td><td class="num" dir="ltr">{{ money(a.accumulated) }}</td>
                        <td class="num" dir="ltr"><b>{{ money(a.book_value) }}</b></td><td class="num" dir="ltr">{{ money(a.monthly) }}</td>
                    </tr>
                    <tr v-if="!assets.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('fa_none') }}</td></tr>
                </tbody>
            </table>
            <Pager :data="assets" />
        </div>

        <Card v-if="agreement" :title="t('fa_agree_title')" acc="violet" style="margin-top:16px" data-card="agreement">
            <div class="note" :class="agrees() ? '' : 'bad'" data-agree style="margin-bottom:10px"><Icon :name="agrees() ? 'check' : 'alert'" size="sm" /><span>{{ agrees() ? t('fa_agree_ok') : t('fa_agree_diff') }}</span></div>
            <div class="tw"><table class="tbl dense">
                <thead><tr><th></th><th class="num">{{ t('fa_ag_register') }}</th><th class="num">{{ t('fa_ag_books') }}</th><th class="num">{{ t('fa_ag_diff') }}</th></tr></thead>
                <tbody><tr v-for="(r, k) in agreement" :key="k" :data-agree-row="k"><td>{{ t('fa_ag_' + k) }}</td><td class="num" dir="ltr">{{ money(r.register) }}</td><td class="num" dir="ltr">{{ money(r.books) }}</td>
                    <td class="num" dir="ltr"><b :class="{ neg: Math.abs(r.difference) >= 0.005 }">{{ money(r.difference) }}</b></td></tr></tbody>
            </table></div>
        </Card>
    </template>

    <template v-else-if="cur === 'financing'">
        <Card :title="t('fa_fin_loans')" acc="amber" pad0 data-card="loans">
            <div class="tw"><table class="tbl dense">
                <thead><tr><th>{{ t('fa_fin_lender') }}</th><th>{{ t('fa_fin_asset') }}</th><th class="num">{{ t('fa_fin_owed') }}</th><th>{{ t('fa_fin_next') }}</th></tr></thead>
                <tbody>
                    <tr v-for="l in financing.loans" :key="l.id" data-loan-row>
                        <td><b>{{ l.lender }}</b><div class="xs mute" dir="ltr">{{ l.code }}</div></td>
                        <td><component :is="l.asset.can_open !== false ? Link : 'span'" v-if="l.asset" :href="l.asset.can_open !== false ? `/assets/${l.asset.id}` : undefined">{{ nm(l.asset) }}</component></td>
                        <td class="num" dir="ltr">{{ money(l.outstanding) }}</td>
                        <td dir="ltr"><span v-if="l.next">{{ l.next.date }} · {{ money(l.next.amount) }}</span><span v-else class="bd ok nodot">{{ t('fa_loan_status_closed') }}</span></td>
                    </tr>
                    <tr v-if="!financing.loans.length"><td colspan="4" class="mute" style="text-align:center;padding:20px">{{ t('fa_fin_none') }}</td></tr>
                </tbody>
            </table></div>
        </Card>
        <Card :title="t('fa_fin_credit')" acc="blue" pad0 style="margin-top:16px" data-card="credit">
            <div class="tw"><table class="tbl dense">
                <thead><tr><th>{{ t('fa_fin_supplier') }}</th><th>{{ t('fa_fin_asset') }}</th><th class="num">{{ t('fa_fin_owed') }}</th><th>{{ t('fa_fin_next') }}</th></tr></thead>
                <tbody>
                    <tr v-for="b in financing.credit" :key="b.id" data-credit-row>
                        <td><b>{{ nm(b.supplier || {}) }}</b><div class="xs mute"><Link :href="`/bills/${b.id}`" dir="ltr">{{ b.number }}</Link></div></td>
                        <td><component :is="b.asset.can_open !== false ? Link : 'span'" v-if="b.asset" :href="b.asset.can_open !== false ? `/assets/${b.asset.id}` : undefined">{{ nm(b.asset) }}</component></td>
                        <td class="num" dir="ltr">{{ money(b.balance) }}</td>
                        <td dir="ltr"><span v-if="b.next">{{ b.next.date }} · {{ money(b.next.amount) }}</span><span v-else class="bd ok nodot">{{ t('fa_plan_status_paid') }}</span></td>
                    </tr>
                    <tr v-if="!financing.credit.length"><td colspan="4" class="mute" style="text-align:center;padding:20px">{{ t('fa_fin_none') }}</td></tr>
                </tbody>
            </table></div>
        </Card>
    </template>

    <template v-else>
        <Card :title="t('fa_dep_title')" acc="teal" data-card="run">
            <div class="row" style="gap:10px;align-items:flex-end;flex-wrap:wrap">
                <div class="fld"><label>{{ t('fa_dep_month') }}</label><input v-model="month" class="inp" name="month" type="month" :max="this_month" dir="ltr" @change="showMonth"><FieldError of="month" /></div>
                <button type="button" class="btn" data-act="run" :disabled="!preview.rows.length" @click="run"><Icon name="refresh" size="sm" />{{ t('fa_dep_run') }}</button>
            </div>
            <div class="hint" style="margin:8px 0">{{ t('fa_dep_hint') }}</div>
            <div v-if="preview.rows.length" class="tw"><table class="tbl dense">
                <thead><tr><th>{{ t('fa_col_asset') }}</th><th>{{ t('fa_dep_due') }}</th><th class="num"></th></tr></thead>
                <tbody>
                    <tr v-for="r in preview.rows" :key="r.id" data-due><td><span class="b">{{ nm(r) }}</span> <span class="xs mute" dir="ltr">{{ r.code }}</span></td><td class="mute" dir="ltr">{{ t('fa_dep_months', { from: r.from, to: r.to }) }}</td><td class="num" dir="ltr">{{ money(r.amount) }}</td></tr>
                    <tr class="tot"><td colspan="2">{{ t('fa_dep_total') }}</td><td class="num" dir="ltr" data-total>{{ money(preview.total) }}</td></tr>
                </tbody>
            </table></div>
            <div v-else class="mute small" data-none>{{ t('fa_dep_none') }}</div>
        </Card>

        <Card :title="t('fa_runs')" acc="blue" pad0 style="margin-top:16px">
            <div class="tw"><table class="tbl dense"><tbody>
                <template v-for="r in runs" :key="r.id">
                    <tr data-run :class="{ 'is-off': r.status === 'cancelled' }">
                        <td><b dir="ltr">{{ r.month }}</b><div class="xs mute" dir="ltr">{{ r.number }}</div></td>
                        <td class="num" dir="ltr">{{ money(r.total) }}</td>
                        <td><span class="bd nodot" :class="r.status === 'posted' ? 'ok' : 'mute'">{{ t('fa_run_status_' + r.status) }}</span></td>
                        <td class="num"><button v-if="r.id === latest_run" type="button" class="btn ghost xs" data-act="ask-cancel" @click="askCancel">{{ t('fa_run_cancel') }}</button></td>
                    </tr>
                    <tr v-if="cancelling && r.id === latest_run" data-cancel-form><td colspan="4"><div class="row" style="gap:8px"><input v-model="reason" class="inp" name="reason" :placeholder="t('fa_run_cancel_reason')" :aria-label="t('fa_run_cancel_reason')">
                        <button type="button" class="btn sm" data-act="cancel-run" :disabled="!reason.trim()" @click="cancelRun(r)">{{ t('fa_run_cancel_confirm') }}</button></div><FieldError of="reason" /></td></tr>
                </template>
                <tr v-if="!runs.length"><td class="mute" style="text-align:center;padding:20px">{{ t('fa_none') }}</td></tr>
            </tbody></table></div>
        </Card>
    </template>
</template>
