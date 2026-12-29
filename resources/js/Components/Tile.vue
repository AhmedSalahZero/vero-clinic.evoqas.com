<script setup>
import Icon from '@/Components/Icon.vue';
defineProps({ label: String, value: [String, Number], icon: String, color: { type: String, default: 'blue' }, note: String });
</script>

<template>
    <div class="tile" :class="'t-' + color">
        <div class="l"><Icon v-if="icon" :name="icon" size="sm" />{{ label }}</div>
        <div class="v"><bdi>{{ value }}</bdi></div>
        <div v-if="note" class="d">{{ note }}</div>
    </div>
</template>
