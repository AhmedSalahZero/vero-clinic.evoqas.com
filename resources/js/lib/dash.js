// Vero Clinics — small helpers for the dashboards.

/** "▲ 6.8% vs last month" — or nothing when there is nothing to compare with. */
export function deltaText(delta, label = '') {
    if (delta === null || delta === undefined) return '';
    const arrow = delta > 0 ? '▲' : delta < 0 ? '▼' : '■';

    return `${arrow} ${Math.abs(delta)}% ${label}`.trim();
}

/** The colour class of a change: up is good, down is bad — except for things where less is better. */
export function deltaTone(delta, lessIsBetter = false) {
    if (delta === null || delta === undefined || delta === 0) return '';
    const good = lessIsBetter ? delta < 0 : delta > 0;

    return good ? 'up' : 'down';
}

/** "2026-11" → "Nov 26" in the language of the page (numbers stay Latin). */
export function monthLabel(ym, locale = 'en') {
    const [y, m] = ym.split('-').map(Number);

    return new Intl.DateTimeFormat(locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-GB', { month: 'short', year: '2-digit', timeZone: 'UTC' }).format(new Date(Date.UTC(y, m - 1, 1)));
}
