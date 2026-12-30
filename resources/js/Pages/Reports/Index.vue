<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// The Reports centre: every report in one place, grouped, with a search. Only the reports this person may open are listed.
const props = defineProps({ groups: Array });
const { t } = useT();

const q = ref('');
const shown = computed(() => {
    const needle = q.value.trim().toLowerCase();

    return props.groups.map((g) => ({ ...g, items: g.items.filter((i) => !needle || `${t('rp_' + i.key)} ${t('rp_' + i.key + '_d')}`.toLowerCase().includes(needle)) })).filter((g) => g.items.length);
});
</script>

<template>
    <Head :title="t('rp_title')" />
    <PageHeader :title="t('rp_title')" :subtitle="t('rp_sub')" />

    <div class="sch" style="margin-bottom:16px;max-width:420px"><Icon name="search" size="sm" class="ic" /><input v-model="q" class="inp" name="q" :placeholder="t('rp_search')" :aria-label="t('rp_search')" data-search></div>

    <Card v-for="g in shown" :key="g.key" :title="t('rp_g_' + g.key)" :acc="g.color" style="margin-bottom:16px" data-group :data-key="g.key">
        <div class="grid" style="gap:10px;grid-template-columns:repeat(auto-fill,minmax(260px,1fr))">
            <Link v-for="i in g.items" :key="i.key" :href="i.href" class="card" data-report :data-key="i.key" style="padding:14px;display:flex;gap:12px;align-items:flex-start;text-decoration:none;color:inherit">
                <Icon :name="i.icon" size="sm" /><div><div class="b">{{ t('rp_' + i.key) }}</div><div class="small mute">{{ t('rp_' + i.key + '_d') }}</div></div>
            </Link>
        </div>
    </Card>
    <div v-if="!shown.length" class="mute" style="text-align:center;padding:30px" data-none>{{ t('rp_none') }}</div>
</template>
