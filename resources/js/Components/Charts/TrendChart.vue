<script setup>
import { computed } from 'vue';
import { areaOf, axisLabel, chartRange, compact, gridValues, linePoints, pathOf, PALETTE } from '@/lib/charts';

// Lines over time (revenue and profit by month …). Plain SVG, no library; every point has a tooltip.
const props = defineProps({
    labels: { type: Array, required: true },                          // one per point, e.g. "2026-11"
    series: { type: Array, required: true },                          // [{ name, data: [..], color? }]
    area: { type: Boolean, default: false },
    title: { type: String, default: '' },
    format: { type: Function, default: compact },
});

const W = 560, H = 220, L = 46, R = 12, T = 12, B = 28;
const iw = W - L - R, ih = H - T - B;
const range = computed(() => chartRange(props.series.flatMap((s) => s.data)));
const grid = computed(() => gridValues(range.value));
const lines = computed(() => props.series.map((s, k) => ({ s, color: s.color || PALETTE[k % PALETTE.length], pts: linePoints(s.data, iw, ih, range.value.max, range.value.min) })));
const y = (v) => T + ((range.value.max - v) / (range.value.max - range.value.min)) * ih;
const every = computed(() => Math.max(1, Math.ceil(props.labels.length / 8)));
</script>

<template>
    <div dir="ltr" class="chartbox">
        <svg class="chart" :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="title" data-chart="trend">
            <g v-for="v in grid" :key="v"><line class="gl" :x1="L" :x2="W - R" :y1="y(v)" :y2="y(v)" /><text :x="L - 6" :y="y(v) + 4" text-anchor="end">{{ format(v) }}</text></g>
            <g :transform="`translate(${L},${T})`">
                <template v-for="(l, k) in lines" :key="k">
                    <path v-if="area" :d="areaOf(l.pts, y(0) - T)" :fill="l.color" opacity=".12" />
                    <path :d="pathOf(l.pts)" fill="none" :stroke="l.color" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" data-line />
                    <circle v-for="(p, i) in l.pts" :key="i" :cx="p.x" :cy="p.y" r="3.2" :fill="l.color"><title>{{ l.s.name }} · {{ labels[i] }} · {{ format(p.v) }}</title></circle>
                </template>
            </g>
            <text v-for="(lab, i) in labels" v-show="(labels.length - 1 - i) % every === 0" :key="lab" :x="L + (labels.length === 1 ? iw / 2 : (i * iw) / (labels.length - 1))" :y="H - 8" text-anchor="middle">{{ axisLabel(lab) }}</text>
        </svg>
        <div v-if="series.length > 1" class="legend" style="margin-top:6px"><span v-for="(l, k) in lines" :key="k"><i :style="{ background: l.color }"></i>{{ l.s.name }}</span></div>
    </div>
</template>
