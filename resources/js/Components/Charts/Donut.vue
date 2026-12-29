<script setup>
import { computed } from 'vue';
import { donutSlices, PALETTE } from '@/lib/charts';

// A ring with a legend: each item's share of the whole. Plain SVG.
const props = defineProps({
    items: { type: Array, required: true },                           // [{ name, value, color? }]
    center: { type: String, default: '' },
    sub: { type: String, default: '' },
    format: { type: Function, default: (v) => String(v) },
    title: { type: String, default: '' },
});

const items = computed(() => props.items.map((i, k) => ({ ...i, color: i.color || PALETTE[k % PALETTE.length] })));
const slices = computed(() => donutSlices(items.value, 70, 46));
</script>

<template>
    <div class="row wrap" style="gap:18px;align-items:center">
        <svg viewBox="-80 -80 160 160" width="150" height="150" role="img" :aria-label="title" data-chart="donut">
            <circle v-if="!slices.length" r="58" fill="none" stroke="var(--line)" stroke-width="24" />
            <path v-for="(s, i) in slices" :key="i" :d="s.d" :fill="s.item.color" data-slice><title>{{ s.item.name }} · {{ format(s.item.value) }} · {{ s.percent }}%</title></path>
            <text x="0" y="2" text-anchor="middle" style="font-size:15px;font-weight:700;fill:var(--ink)">{{ center }}</text>
            <text x="0" y="18" text-anchor="middle" style="font-size:9px;fill:var(--faint)">{{ sub }}</text>
        </svg>
        <div class="col" style="gap:6px;min-width:130px;flex:1">
            <div v-for="(i, k) in items" :key="k" class="row small" data-legend><i :style="{ background: i.color, width: '10px', height: '10px', borderRadius: '3px', display: 'inline-block' }"></i><span>{{ i.name }}</span><span class="sp"></span><b dir="ltr">{{ format(i.value) }}</b></div>
        </div>
    </div>
</template>
