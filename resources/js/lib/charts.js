// Vero Clinics — the small calculations behind the charts. Pure numbers, no drawing: the components only place what this works out.

/** 1234 → "1.2K", 2500000 → "2.5M", 950 → "950". */
export function compact(n) {
    const v = Number(n) || 0;
    const a = Math.abs(v);
    const f = (x, s) => `${(Math.round(x * 10) / 10).toString().replace(/\.0$/, '')}${s}`;
    if (a >= 1e9) return f(v / 1e9, 'B');
    if (a >= 1e6) return f(v / 1e6, 'M');
    if (a >= 1e3) return f(v / 1e3, 'K');

    return String(Math.round(v * 10) / 10).replace(/\.0$/, '');
}

/** The next "round" number above a value: 1, 2, 5 or 10 times a power of ten. 0 or less gives 1. */
export function niceMax(v) {
    if (!(v > 0)) return 1;
    const p = 10 ** Math.floor(Math.log10(v));
    const m = v / p;

    return (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * p;
}

/** Evenly spaced values from 0 to the top, for the grid lines. */
export function ticks(max, count = 4) {
    return Array.from({ length: count + 1 }, (_, i) => (max * i) / count);
}

/** Where each value of a line sits in a box (x spread evenly, y measured from the bottom). A single value sits in the middle. */
export function linePoints(values, width, height, max) {
    const n = values.length;

    return values.map((v, i) => ({ x: n === 1 ? width / 2 : (i * width) / (n - 1), y: height - (Math.max(0, v) / (max || 1)) * height, v }));
}

/** "M0,10 L5,4 …" for a line through the points. */
export function pathOf(points) {
    return points.map((p, i) => `${i ? 'L' : 'M'}${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' ');
}

/** The same line closed down to the bottom, for an area under it. */
export function areaOf(points, height) {
    if (!points.length) return '';

    return `${pathOf(points)} L${points[points.length - 1].x.toFixed(1)},${height} L${points[0].x.toFixed(1)},${height} Z`;
}

/**
 * Bars for groups of series: each group has one bar per series side by side, or stacked.
 * Returns { max, bars: [{ group, series, x, y, w, h, v }] } in a box of width × height.
 */
export function barLayout(series, groups, width, height, stacked = false) {
    const totals = Array.from({ length: groups }, (_, g) => series.reduce((a, s) => a + Math.max(0, s.data[g] ?? 0), 0));
    const top = stacked ? Math.max(...totals, 0) : Math.max(...series.flatMap((s) => s.data.map((v) => Math.max(0, v ?? 0))), 0);
    const max = niceMax(top);
    const slot = width / Math.max(1, groups);
    const gap = slot * 0.22;
    const inner = slot - gap;
    const each = stacked ? inner : inner / Math.max(1, series.length);
    const bars = [];

    for (let g = 0; g < groups; g++) {
        let base = 0;
        series.forEach((s, k) => {
            const v = Math.max(0, s.data[g] ?? 0);
            const h = (v / max) * height;
            bars.push({ group: g, series: k, v, w: each, h, x: g * slot + gap / 2 + (stacked ? 0 : k * each), y: stacked ? height - base - h : height - h });
            base += h;
        });
    }

    return { max, bars };
}

/** Slices of a ring: [{ item, percent, d }] where d draws the slice between two circles around (0,0). Empty or all-zero gives nothing. */
export function donutSlices(items, outer, inner) {
    const total = items.reduce((a, i) => a + Math.max(0, i.value), 0);
    if (total <= 0) return [];

    let angle = -Math.PI / 2;
    const pt = (r, a) => `${(r * Math.cos(a)).toFixed(2)},${(r * Math.sin(a)).toFixed(2)}`;

    return items.filter((i) => i.value > 0).map((item) => {
        const frac = item.value / total;
        const sweep = frac >= 0.9999 ? Math.PI * 2 - 0.0001 : frac * Math.PI * 2;
        const a0 = angle;
        const a1 = angle + sweep;
        angle = a1;
        const large = sweep > Math.PI ? 1 : 0;

        return { item, percent: Math.round(frac * 1000) / 10, d: `M${pt(outer, a0)} A${outer},${outer} 0 ${large} 1 ${pt(outer, a1)} L${pt(inner, a1)} A${inner},${inner} 0 ${large} 0 ${pt(inner, a0)} Z` };
    });
}

/** Horizontal bars: each value as a share of the biggest. */
export function hbarWidths(items) {
    const max = Math.max(...items.map((i) => Math.max(0, i.value)), 0);

    return items.map((i) => ({ item: i, share: max > 0 ? Math.max(0, i.value) / max : 0 }));
}

export const PALETTE = ['var(--c1)', 'var(--c2)', 'var(--c3)', 'var(--c4)', 'var(--c5)', 'var(--c6)', 'var(--c7)', 'var(--c8)'];
