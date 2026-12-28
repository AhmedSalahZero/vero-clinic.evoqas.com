<script setup>
import { Link } from '@inertiajs/vue3';
import { useT } from '@/composables/useT';

// Previous / next for an Inertia paginator ({ from, to, total, prev_page_url, next_page_url }).
defineProps({ data: { type: Object, required: true } });
const { t } = useT();
</script>

<template>
    <div v-if="data.total > 0" class="pager">
        <span>{{ t('showing_range', { first: data.from, last: data.to, count: data.total }) }}</span>
        <span style="flex:1"></span>
        <Link v-if="data.prev_page_url" :href="data.prev_page_url" class="btn line sm" preserve-scroll>{{ t('previous') }}</Link>
        <Link v-if="data.next_page_url" :href="data.next_page_url" class="btn line sm" preserve-scroll>{{ t('next') }}</Link>
    </div>
</template>
