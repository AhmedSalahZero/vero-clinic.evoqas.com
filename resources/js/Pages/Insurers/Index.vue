<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

defineProps({ insurers: Array, currency: String, today: String, one_branch: Boolean });
const { t, nm } = useT();

const ACC = ['blue', 'teal', 'green', 'violet', 'amber', 'pink'];
const used = (i) => (i.credit_limit ? Math.min(100, Math.round((i.outstanding / i.credit_limit) * 100)) : 0);
</script>

<template>
    <Head :title="t('ins_title')" />
    <PageHeader :title="t('ins_title')" :subtitle="t('ins_sub')">
        <Link href="/insurers/create" class="btn"><Icon name="plus" size="sm" />{{ t('ins_new') }}</Link>
    </PageHeader>

    <div v-if="insurers.length" class="grid g3">
        <Card v-for="(i, k) in insurers" :key="i.id" :title="nm(i)" :acc="ACC[k % ACC.length]" :class="{ 'is-off': !i.is_active }">
            <div class="row mb" style="gap:6px;flex-wrap:wrap">
                <span class="bd nodot" :class="i.type === 'corporate' ? 'vio' : 'info'">{{ t('ins_type_' + i.type) }}</span>
                <span v-if="i.copay !== null" class="bd mute nodot">{{ t('ins_copay', { n: i.copay }) }}</span>
                <span v-else class="bd warn">{{ t('ins_no_contract') }}</span>
                <span v-if="!i.is_active" class="bd mute nodot">{{ t('ins_inactive') }}</span>
            </div>
            <dl class="kv">
                <dt>{{ t('ins_credit_terms') }}</dt><dd>{{ t('ins_days', { n: i.credit_terms_days }) }}</dd>
                <dt>{{ t('ins_credit_limit') }}</dt><dd dir="ltr">{{ i.credit_limit === null ? t('ins_no_limit') : money(i.credit_limit) + ' ' + currency }}</dd>
                <dt>{{ t('ins_outstanding') }}</dt><dd dir="ltr"><b>{{ money(i.outstanding) }} {{ currency }}</b></dd>
                <dt>{{ t('ins_patients') }}</dt><dd>{{ i.patients }}</dd>
            </dl>
            <template v-if="i.credit_limit && !one_branch"><div class="pbar mt"><i :style="{ width: used(i) + '%' }"></i></div><div class="xs mute mt2">{{ t('ins_credit_used') }}</div></template>
            <Link :href="`/insurers/${i.id}`" class="btn line sm mt" style="width:100%">{{ t('ins_open') }}</Link>
        </Card>
    </div>
    <div v-else class="empty" style="padding:40px">{{ t('ins_none') }}<div class="small">{{ t('ins_none_hint') }}</div></div>
</template>
