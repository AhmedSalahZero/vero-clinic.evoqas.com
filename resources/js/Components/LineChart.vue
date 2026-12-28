<script setup>
import { computed } from 'vue';

// A small two-line chart (blood pressure over visits). Plain SVG, no library. Each point has a tooltip.
const props = defineProps({
    points: { type: Array, required: true },                       // [{ date, a, b }]
    labels: { type: Array, default: () => ['A', 'B'] },            // the names of the two lines
    colors: { type: Array, default: () => ['var(--red)', 'var(--blue)'] },
    title: { type: String, default: '' },
});

const W = 560, H = 220, L = 38, R = 14, T = 14, B = 30;
const lo = computed(() => Math.floor((Math.min(...props.points.map((p) => p.b)) - 10) / 10) * 10);
const hi = computed(() => Math.ceil((Math.max(...props.points.map((p) => p.a)) + 10) / 10) * 10);
const x = (i) => (props.points.length === 1 ? (L + W - R) / 2 : L + (i * (W - L - R)) / (props.points.length - 1));
const y = (v) => T + ((hi.value - v) * (H - T - B)) / Math.max(1, hi.value - lo.value);
const grid = computed(() => { const out = []; for (let v = lo.value; v <= hi.value; v += (hi.value - lo.value) > 80 ? 20 : 10) out.push(v); return out; });
const path = (key) => props.points.map((p, i) => `${i ? 'L' : 'M'}${x(i).toFixed(1)},${y(p[key]).toFixed(1)}`).join(' ');
</script>

<template>
    <div>
        <svg class="chart" :viewBox="`0 0 ${W} ${H}`" role="img" :aria-label="title">
            <g v-for="v in grid" :key="v">
                <line class="gl" :x1="L" :x2="W - R" :y1="y(v)" :y2="y(v)" />
                <text :x="L - 6" :y="y(v) + 4" text-anchor="end">{{ v }}</text>
            </g>
            <line class="ax" :x1="L" :x2="W - R" :y1="H - B" :y2="H - B" />
            <path :d="path('a')" fill="none" :stroke="colors[0]" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
            <path :d="path('b')" fill="none" :stroke="colors[1]" stroke-width="2.4" stroke-linejoin="round" stroke-linecap="round" />
            <template v-for="(p, i) in points" :key="i">
                <circle :cx="x(i)" :cy="y(p.a)" r="4" :fill="colors[0]"><title>{{ labels[0] }} {{ p.a }} · {{ p.date }}</title></circle>
                <circle :cx="x(i)" :cy="y(p.b)" r="4" :fill="colors[1]"><title>{{ labels[1] }} {{ p.b }} · {{ p.date }}</title></circle>
                <text :x="x(i)" :y="H - 10" text-anchor="middle">{{ p.date.slice(5) }}</text>
            </template>
        </svg>
        <div class="legend" style="margin-top:6px"><span><i :style="{ background: colors[0] }"></i>{{ labels[0] }}</span><span><i :style="{ background: colors[1] }"></i>{{ labels[1] }}</span></div>
    </div>
</template>
