<script setup>
import { nextTick } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useT } from '@/composables/useT';

// Previous / next for an Inertia paginator ({ from, to, total, prev_page_url, next_page_url }).
defineProps({ data: { type: Object, required: true } });
const { t } = useT();
// The buttons are under the list: the new page is read from its first row. The page may have been drawn again, so the list is looked up.
const top = async () => {
    await nextTick();
    const list = document.querySelector('.pager')?.parentElement;
    if (list && list.getBoundingClientRect().top < (parseFloat(getComputedStyle(list).scrollMarginTop) || 0)) list.scrollIntoView();
};
</script>

<template>
    <div v-if="data.total > 0" class="pager">
        <span>{{ t('showing_range', { first: data.from, last: data.to, count: data.total }) }}</span>
        <span style="flex:1"></span>
        <Link v-if="data.prev_page_url" :href="data.prev_page_url" class="btn line sm" preserve-scroll @success="top">{{ t('previous') }}</Link>
        <Link v-if="data.next_page_url" :href="data.next_page_url" class="btn line sm" preserve-scroll @success="top">{{ t('next') }}</Link>
    </div>
</template>
