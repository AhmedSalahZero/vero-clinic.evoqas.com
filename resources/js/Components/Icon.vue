<script setup>
import { computed } from 'vue';
import { ICONS } from '@/lib/icons';

const props = defineProps({ name: { type: String, required: true }, size: { type: String, default: '' } });
const body = computed(() => ICONS[props.name] || ICONS.info);
</script>

<template>
    <svg :class="['ic', size]" viewBox="0 0 24 24" aria-hidden="true" v-html="body" />
</template>
