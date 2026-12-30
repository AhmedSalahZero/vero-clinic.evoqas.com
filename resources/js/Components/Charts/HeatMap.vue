<script setup>
import { computed } from 'vue';

// When people arrive: weekdays down, hours across, the darker the busier (never so dark that the number is lost). Plain HTML grid.
const props = defineProps({
    hours: { type: Array, required: true },                            // [8, 9, …]
    data: { type: Array, required: true },                             // 7 rows (Monday first) of counts, one per hour
    days: { type: Array, required: true },                             // the 7 names
});

const max = computed(() => Math.max(1, ...props.data.flat()));
const shade = (v) => (v === 0 ? 'transparent' : `color-mix(in srgb, var(--c1) ${Math.round(18 + (v / max.value) * 42)}%, transparent)`);
</script>

<template>
    <div dir="ltr" style="overflow-x:auto">
        <table class="heat" data-chart="heat" style="border-collapse:separate;border-spacing:3px;font-size:11px">
            <thead><tr><th></th><th v-for="h in hours" :key="h" class="mute" style="font-weight:500">{{ h }}</th></tr></thead>
            <tbody>
                <tr v-for="(row, d) in data" :key="d">
                    <th class="mute" style="font-weight:500;text-align:end;padding-inline-end:6px;white-space:nowrap">{{ days[d] }}</th>
                    <td v-for="(v, i) in row" :key="i" data-cell :title="`${days[d]} ${hours[i]}:00 — ${v}`" :style="{ background: shade(v), width: '30px', height: '24px', textAlign: 'center', borderRadius: '5px', border: '1px solid var(--line)' }">{{ v || '' }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
