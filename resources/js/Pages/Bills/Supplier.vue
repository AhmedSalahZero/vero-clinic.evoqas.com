<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

defineProps({ supplier: Object, rows: Array, owed: Number, currency: String });
const { t, nm } = useT();
</script>

<template>
    <Head :title="nm(supplier)" />
    <PageHeader :title="nm(supplier)" :subtitle="t('px_statement')"><Link href="/bills" class="btn line">{{ t('px_back_bills') }}</Link></PageHeader>

    <div class="tw"><table class="tbl dense">
        <thead><tr><th>{{ t('px_col_date') }}</th><th>{{ t('px_col_no') }}</th><th class="num">{{ t('px_stmt_bill') }}</th><th class="num">{{ t('px_stmt_payment') }}</th><th class="num">{{ t('px_col_balance') }}</th></tr></thead>
        <tbody>
            <tr v-for="(r, i) in rows" :key="i" data-test="px-stmt-row">
                <td dir="ltr" style="text-align:start">{{ r.date }}</td>
                <td><Link v-if="r.id" :href="`/bills/${r.id}`" class="b" dir="ltr" style="text-align:start">{{ r.number }}</Link><span v-else dir="ltr">{{ r.number }}</span></td>
                <td class="num" dir="ltr">{{ r.debit ? money(r.debit) : '' }}</td><td class="num" dir="ltr">{{ r.credit ? money(r.credit) : '' }}</td><td class="num" dir="ltr">{{ money(r.balance) }}</td>
            </tr>
            <tr v-if="!rows.length"><td colspan="5" class="mute" style="text-align:center;padding:32px">{{ t('px_none') }}</td></tr>
            <tr><td colspan="4"><b>{{ t('px_owed_now') }}</b></td><td class="num" dir="ltr"><b data-test="px-stmt-owed">{{ money(owed) }} {{ currency }}</b></td></tr>
        </tbody>
    </table></div>
</template>
