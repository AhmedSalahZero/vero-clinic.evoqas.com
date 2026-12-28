<script setup>
import { computed } from 'vue';

// An avatar with initials, a name and a small line under it (the prototype's "person" cell).
const props = defineProps({ name: String, sub: String, idx: { type: Number, default: 0 }, size: { type: String, default: 's' } });
const COLORS = ['var(--c1)', 'var(--c2)', 'var(--c3)', 'var(--c4)', 'var(--c5)', 'var(--c6)', 'var(--c7)', 'var(--c8)'];
const initials = computed(() => (props.name || '?').replace(/^(Dr\.|د\.)\s*/, '').split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase());
</script>

<template>
    <div class="cell">
        <span class="av" :class="size" :style="{ background: COLORS[Math.abs(idx) % COLORS.length] }">{{ initials }}</span>
        <div>
            <div class="t">{{ name }}</div>
            <div v-if="sub || $slots.sub" class="s"><slot name="sub">{{ sub }}</slot></div>
        </div>
    </div>
</template>
