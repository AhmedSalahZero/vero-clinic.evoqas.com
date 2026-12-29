<script setup>
import { computed } from 'vue';
import { axisLabel, barLayout, compact, gridValues, PALETTE } from '@/lib/charts';

// Bars for each label, one per series side by side or stacked. Plain SVG.
const props = defineProps({
    labels: { type: Array, required: true },
    series: { type: Array, required: true },                          // [{ name, data: [..], color? }]
    stacked: { type: Boolean, default: false },
    title: { type: String, default: '' },
    format: { type: Function, default: compact },
    rawLabels: { type: Boolean, default: false },                    // names, not dates: shown as they are
});

const W = 560, H = 220, L = 46, R = 8, T = 12, B = 28;
const iw = W - L - R, ih = H - T - B;
const lay = computed(() => barLayout(props.series, props.labels.length, iw, ih, props.stacked));
const grid = computed(() => gridValues(lay.value));
const y = (v) => T + ((lay.value.max - v) / (lay.value.max - lay.value.min)) * ih;
const color = (k) => props.series[k].color || PALETTE[k % PALETTE.length];
const every = computed(() => Math.max(1, Math.ceil(props.labels.length / 8)));
</script>

<template>
    <div dir="ltr" class="chartbox">
        <svg class="chart" :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="title" data-chart="bars">
            <g v-for="v in grid" :key="v"><line class="gl" :x1="L" :x2="W - R" :y1="y(v)" :y2="y(v)" /><text :x="L - 6" :y="y(v) + 4" text-anchor="end">{{ format(v) }}</text></g>
            <g :transform="`translate(${L},${T})`">
                <rect v-for="(b, i) in lay.bars" :key="i" :x="b.x" :y="b.y" :width="Math.max(1, b.w)" :height="b.h" :fill="color(b.series)" rx="2" data-bar><title>{{ series[b.series].name }} · {{ labels[b.group] }} · {{ format(b.v) }}</title></rect>
            </g>
            <text v-for="(lab, i) in labels" v-show="(labels.length - 1 - i) % every === 0" :key="lab" :x="L + (i + 0.5) * (iw / labels.length)" :y="H - 8" text-anchor="middle">{{ rawLabels ? lab : axisLabel(lab) }}</text>
        </svg>
        <div v-if="series.length > 1" class="legend" style="margin-top:6px"><span v-for="(s, k) in series" :key="k"><i :style="{ background: color(k) }"></i>{{ s.name }}</span></div>
    </div>
</template>
