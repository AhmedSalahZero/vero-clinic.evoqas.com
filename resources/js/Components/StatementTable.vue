<script setup>
import { Link } from '@inertiajs/vue3';
import { money } from '@/lib/format';

const props = defineProps({ rows: Array, compare: Boolean, trace: Boolean, days: { type: Object, default: null }, prefix: { type: String, default: 'st' }, priorLabel: String, amountLabel: String, itemLabel: String });
// the account opens on the days and the branch of the figure that was pressed
const href = (code) => { const q = new URLSearchParams(props.days ?? {}).toString(); return `/auditor/ledger/${code}${q ? `?${q}` : ''}`; };
</script>

<template>
    <div class="tw"><table class="tbl dense st-tbl">
        <thead><tr><th>{{ itemLabel }}</th><th class="num">{{ amountLabel }}</th><th v-if="compare" class="num">{{ priorLabel }}</th></tr></thead>
        <tbody>
            <template v-for="(r, i) in rows" :key="i">
                <tr v-if="r.k === 'head'" class="st-head" :data-test="prefix + '-head'"><td :colspan="compare ? 3 : 2">{{ r.label }}</td></tr>
                <tr v-else :class="'st-' + r.k" :data-test="prefix + '-' + r.k">
                    <td :class="{ 'st-ind': r.k === 'line' }">
                        <Link v-if="trace && r.code" :href="href(r.code)" class="st-link">{{ r.label }}</Link><template v-else>{{ r.label }}</template>
                    </td>
                    <td class="num" dir="ltr" :class="{ neg: r.amount < 0 }">{{ r.k === 'pct' ? r.amount + '%' : money(r.amount) }}</td>
                    <td v-if="compare" class="num mute" dir="ltr">{{ r.prior === null || r.prior === undefined ? '' : r.k === 'pct' ? r.prior + '%' : money(r.prior) }}</td>
                </tr>
            </template>
        </tbody>
    </table></div>
</template>

<style scoped>
.st-head td { font-weight: 700; background: var(--hover); padding-top: 10px; }
.st-ind { padding-inline-start: 22px; }
.st-sub td { font-weight: 600; border-top: 1px solid var(--line, #ccc); }
.st-total td { font-weight: 700; border-top: 2px solid var(--line, #999); }
.st-pct td { font-style: italic; color: var(--mute, #777); font-size: .92em; }
.st-link { color: inherit; text-decoration: none; }
.st-link:hover { text-decoration: underline; }
</style>
