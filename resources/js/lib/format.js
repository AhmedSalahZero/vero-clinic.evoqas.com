// Vero Clinics — one place for how numbers are written on screen.
// Before this file, 18 screens each carried their own copy of the money formatter.
// Rules: Western digits (0-9) in both languages, thousands commas, at most 2 decimals, never "-0".

const formatter = new Intl.NumberFormat('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });

/** 1234.5 -> "1,234.5"   ·   nothing / nonsense -> "0"   ·   a tiny negative that rounds to zero -> "0" (never "-0") */
export function money(value) {
    const n = Number(value);
    if (!Number.isFinite(n)) return '0';
    const rounded = Math.round(n * 100) / 100;
    return formatter.format(rounded === 0 ? 0 : rounded);
}

/** The same number inside a sentence: kept apart from the words around it, so the minus stays before it in Arabic too. */
export function moneyIn(value) {
    return `\u2066${money(value)}\u2069`;
}

/** The size of an amount, without its sign: only where words beside it say which way it goes ("50 short"). */
export function moneyAbs(value) {
    const n = Number(value);
    return money(Number.isFinite(n) ? Math.abs(n) : 0);
}

/** 3 of 10 users -> 30. Never above 100, and 0 when there is no limit. */
export function percentOf(part, whole) {
    const p = Number(part);
    const w = Number(whole);
    if (!w || !Number.isFinite(w) || !Number.isFinite(p)) return 0;
    return Math.min(100, Math.round((p / w) * 100));
}

const compactFormatter = new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 });

/** 1250000 -> "1.3M"   ·   used on small tiles where the full figure will not fit */
export function compact(value) {
    const n = Number(value);
    return compactFormatter.format(Number.isFinite(n) ? n : 0);
}

// ── dates ────────────────────────────────────────────────────────────────────
// A date on screen is a plain calendar date ("2026-11-02") in the clinic's own day. Two traps this avoids:
//  · new Date().toISOString() is the UTC day, so between midnight and 2 a.m. in Cairo it is still "yesterday";
//  · adding months with setMonth() spills over (31 January + 1 month becomes 3 March).

/** A Date as "YYYY-MM-DD" in local time. */
export function toDateString(date) {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/** Today as "YYYY-MM-DD" in local time. */
export function today() {
    return toDateString(new Date());
}

/** "YYYY-MM-DD" (or a longer ISO text) as a local Date at midnight, whatever the time zone. */
export function parseDate(text) {
    const [y, m, d] = String(text).slice(0, 10).split('-').map(Number);
    return new Date(y, m - 1, d);
}

/** Adds whole months and never spills into the month after: 31 January + 1 month = 28 February. */
export function addMonths(date, months) {
    const wanted = date.getDate();
    const moved = new Date(date.getFullYear(), date.getMonth() + months, 1);
    const lastDay = new Date(moved.getFullYear(), moved.getMonth() + 1, 0).getDate();
    moved.setDate(Math.min(wanted, lastDay));
    return moved;
}
