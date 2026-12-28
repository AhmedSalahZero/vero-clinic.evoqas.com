<script setup>
import { computed } from 'vue';
import { compact, hbarWidths, PALETTE } from '@/lib/charts';

// A list of horizontal bars, each as a share of the biggest.
const props = defineProps({
    items: { type: Array, required: true },                           // [{ name, value, color? }]
    format: { type: Function, default: compact },
    empty: { type: String, default: '' },
});

const rows = computed(() => hbarWidths(props.items));
</script>

<template>
    <div class="col" style="gap:10px">
        <div v-for="(r, k) in rows" :key="k" data-hbar>
            <div class="row small" style="margin-bottom:3px"><span>{{ r.item.name }}</span><span class="sp"></span><b dir="ltr">{{ format(r.item.value) }}</b></div>
            <div style="height:8px;border-radius:6px;background:var(--line)"><div :style="{ width: (r.share * 100).toFixed(1) + '%', height: '8px', borderRadius: '6px', background: r.item.color || PALETTE[k % PALETTE.length] }" data-fill></div></div>
        </div>
        <div v-if="!rows.length" class="mute small" data-empty>{{ empty }}</div>
    </div>
</template>
