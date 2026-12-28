// Vero Clinics — the same "is this value low, high or normal" rule the server uses (app/Support/ResultFlags.php), so the
// screen can show the mark while the technician types. Both are checked against ONE hand-written answer sheet:
// tests/Fixtures/lab_flag_cases.json.

const ARABIC = '٠١٢٣٤٥٦٧٨٩';
const PERSIAN = '۰۱۲۳۴۵۶۷۸۹';

/** The number typed, or null when it is not a plain number. "1,5" is 1.5; "1,200" is 1200 (a comma before exactly three digits is a thousands comma). */
export function resultNumber(value) {
    if (value === null || value === undefined) return null;

    let v = String(value).trim()
        .replace(/[٠-٩]/g, (d) => String(ARABIC.indexOf(d)))
        .replace(/[۰-۹]/g, (d) => String(PERSIAN.indexOf(d)))
        .replace(/٫/g, '.').replace(/٬/g, ',').replace(/ /g, '');

    if (v === '') return null;

    if (/^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(v)) v = v.replace(/,/g, '');
    else if (/^-?\d+,\d+$/.test(v)) v = v.replace(',', '.');

    return /^-?\d+(\.\d+)?$/.test(v) ? Number(v) : null;
}

/** 'low' | 'high' | 'normal' | null (no mark). The two ends of the range are normal themselves. */
export function resultFlag(value, low, high) {
    const n = resultNumber(value);
    const lo = low === '' || low === undefined ? null : low;
    const hi = high === '' || high === undefined ? null : high;

    if (n === null || (lo === null && hi === null)) return null;
    if (lo !== null && n < Number(lo)) return 'low';
    if (hi !== null && n > Number(hi)) return 'high';

    return 'normal';
}

const fmt = (n) => String(parseFloat(Number(n).toFixed(4)));

/** "12 – 16", "≤ 5.7", "≥ 3.5" or "". */
export function rangeText(low, high) {
    const has = (x) => x !== null && x !== undefined && x !== '';

    if (has(low) && has(high)) return `${fmt(low)} – ${fmt(high)}`;
    if (has(low)) return `≥ ${fmt(low)}`;
    if (has(high)) return `≤ ${fmt(high)}`;

    return '';
}
