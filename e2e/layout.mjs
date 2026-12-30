// What the eye sees and a picture alone does not tell: measured on the drawn page. Each function gives a list of problems, empty = fine.

/** Cut, overlapping or lost text, sideways scroll, wrong direction, words that are not words. `inside` limits it to an open window. */
export const layout = (page, lang, inside = null) => page.evaluate(([lang, inside]) => {
    const drawer = window.innerWidth <= 1000 && !document.body.classList.contains('nav-open');   // the closed menu of a phone waits outside the screen
    const bad = [], root = (inside && document.querySelector(inside)) || document.body, W = document.documentElement.clientWidth, H = window.innerHeight;
    const say = (kind, el, more = '') => bad.push(`${kind}: ${name(el)}${more ? ` (${more})` : ''}`);
    const name = (el) => { const c = [...el.classList].slice(0, 2).join('.'); const t = (el.innerText ?? el.textContent ?? '').trim().replace(/\s+/g, ' ').slice(0, 45); return `<${el.tagName.toLowerCase()}${c ? `.${c}` : ''}> "${t}"`; };
    const css = new Map(), style = (el) => css.get(el) ?? css.set(el, getComputedStyle(el)).get(el);
    const up = function* (el) { for (let e = el; e && e !== document.documentElement; e = e.parentElement) yield e; };
    const seen = (el) => { const b = el.getBoundingClientRect(); return b.width > 0 && b.height > 0 && el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) && !(drawer && el.closest('.side')); };
    const scrolls = (v) => v === 'auto' || v === 'scroll', hides = (v) => v === 'hidden' || v === 'clip';

    if (document.documentElement.scrollWidth - W > 1) bad.push(`sideways scroll: ${document.documentElement.scrollWidth - W}px`);
    if (document.documentElement.dir !== (lang === 'ar' ? 'rtl' : 'ltr') || document.documentElement.lang !== lang) bad.push(`direction: ${document.documentElement.lang} ${document.documentElement.dir}`);

    // ── the text, piece by piece ──
    const pieces = [], walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let n; (n = walk.nextNode());) {
        const el = n.parentElement, words = n.textContent.trim();
        if (!words || ['SCRIPT', 'STYLE', 'OPTION', 'TITLE'].includes(el.tagName) || !seen(el)) continue;
        const range = document.createRange(); range.selectNodeContents(n);
        const boxes = [...range.getClientRects()].filter((b) => b.width > 1 && b.height > 1);
        if (!boxes.length) continue;
        const b = { left: Math.min(...boxes.map((x) => x.left)), right: Math.max(...boxes.map((x) => x.right)), top: Math.min(...boxes.map((x) => x.top)), bottom: Math.max(...boxes.map((x) => x.bottom)) };
        const svg = el.closest('svg');
        if (svg) {
            const s = svg.getBoundingClientRect(), g = el.getBoundingClientRect();
            const out = Math.max(s.left - g.left, g.right - s.right);
            if (out > 1.5 && hides(style(svg).overflowX)) say('cut in the chart', el, `${out.toFixed(0)}px`);
            continue;
        }
        let layer = null, moves = false, dots = false;
        for (const e of up(el)) {
            const s = style(e), r = e.getBoundingClientRect();
            if (s.position === 'fixed' || s.position === 'sticky') layer ??= e;
            if (s.textOverflow === 'ellipsis' || (s.webkitLineClamp && s.webkitLineClamp !== 'none')) dots = true;
            const x = Math.max(r.left - b.left, b.right - r.right), y = Math.max(r.top - b.top, b.bottom - r.bottom);
            if (!moves && hides(s.overflowX) && x > 2 && !dots) { say('cut', el, `${x.toFixed(0)}px by ${name(e).slice(0, 40)}`); break; }
            if (!moves && hides(s.overflowY) && y > 3 && !dots) { say('cut below', el, `${y.toFixed(0)}px`); break; }
            if (scrolls(s.overflowX)) moves = true;
            if (e !== el && e.matches('button, .btn, .chip, .bd, .kpi, .tile, .card, .mf, .mh') && !moves && !dots && x > 2) { say('runs out of its box', el, `${x.toFixed(0)}px out of ${name(e).slice(0, 40)}`); break; }
        }
        if (!moves && !dots && (b.left < -1.5 || b.right > W + 1.5)) say('off the screen', el, `${Math.max(-b.left, b.right - W).toFixed(0)}px`);
        pieces.push({ el, layer, b, boxes, dots });
    }

    // buttons and fields that leave the box they are drawn in, or the screen
    for (const el of root.querySelectorAll('button, .btn, input, select, textarea')) {
        if (!seen(el) || el.type === 'checkbox' || el.type === 'radio') continue;
        if (el.matches('input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file])') && seen(el) && el.getBoundingClientRect().width < 60) bad.push(`too narrow to type in: ${el.name || el.placeholder} is ${el.getBoundingClientRect().width.toFixed(0)}px`);
        if (el.matches('.sch > .ic') && seen(el)) { const i = el.getBoundingClientRect(), b = el.parentElement.querySelector('input').getBoundingClientRect(); if (i.top < b.top || i.bottom > b.bottom || i.left < b.left || i.right > b.right) bad.push('the search icon is outside its field'); }
        const b = el.getBoundingClientRect();
        for (const e of up(el.parentElement)) {
            const s = style(e);
            if (scrolls(s.overflowX)) break;
            const r = e.getBoundingClientRect(), x = Math.max(r.left - b.left, b.right - r.right);
            if (x > 2 && (hides(s.overflowX) || e.matches('.mdl, .mf, .mh, .mc, .card, .toolbar, main'))) { say('runs out', el, `${x.toFixed(0)}px out of ${name(e).slice(0, 30)}`); break; }
        }
    }

    // two texts on top of each other
    const flat = pieces.filter((p) => !p.layer && !p.dots);
    for (let i = 0; i < flat.length; i++) for (let j = i + 1; j < flat.length && j < i + 60; j++) {
        const a = flat[i], c = flat[j];
        if (a.el === c.el || a.el.contains(c.el) || c.el.contains(a.el)) continue;
        const meet = (x, y) => Math.min(x.right, y.right) - Math.max(x.left, y.left) > 3 && Math.min(x.bottom, y.bottom) - Math.max(x.top, y.top) > 6;
        if (meet(a.b, c.b) && a.boxes.some((x) => c.boxes.some((y) => meet(x, y)))) say('on top of each other', a.el, name(c.el));
    }

    // ── the words ──
    const words = [root.innerText, ...[...root.querySelectorAll('[placeholder],[title],[aria-label]')].filter(seen).flatMap((e) => [e.placeholder, e.title, e.getAttribute('aria-label')])].filter(Boolean).join('\n');
    const strange = [[/(^|[\s(،])(:[a-z][a-z_]{1,})/gm, 'placeholder left'], [/(?<![\w@./-])([a-z]{2,4}_[a-z0-9_]+)(?![\w@./-])/g, 'key instead of a word'], [/\b(undefined|NaN|\[object \w+\]|Invalid Date)\b/g, 'not a word']];
    for (const [rule, what] of strange) for (const m of new Set([...words.matchAll(rule)].map((x) => (x[2] ?? x[1]).trim()))) bad.push(`${what}: ${m}`);

    return [...new Set(bad)];
}, [lang, inside]);

/** The end of the page has to come out above the bar at the bottom of a phone. */
export const hiddenEnd = (page) => page.evaluate(() => {
    const bar = document.querySelector('.bnav'), main = document.querySelector('main');
    if (!bar || !main || getComputedStyle(bar).display === 'none') return [];
    const y = window.scrollY; window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'instant' });
    const last = Math.max(...[...main.children].map((e) => e.getBoundingClientRect().bottom)), top = bar.getBoundingClientRect().top;
    window.scrollTo({ top: y, behavior: 'instant' });
    return last > top + 1 ? [`the end of the page is under the bar: ${(last - top).toFixed(0)}px`] : [];
});

/** Fields, buttons and pictures that a screen reader cannot name (axe is not in the project). */
export const nameless = (page, inside = 'body') => page.evaluate((inside) => {
    const seen = (el) => { const b = el.getBoundingClientRect(); return b.width > 0 && b.height > 0; };
    const has = (el) => [el.getAttribute('aria-label'), el.title, ...(el.getAttribute('aria-labelledby') ?? '').split(' ').map((i) => i && document.getElementById(i)?.innerText)].some((x) => x?.trim());
    const out = [];
    for (const el of document.querySelector(inside)?.querySelectorAll('input, select, textarea, button, a[href], img') ?? []) {
        if (!seen(el) || el.type === 'hidden') continue;
        const near = el.closest('.fld')?.querySelector('label')?.innerText ?? el.placeholder ?? el.name ?? '';
        if (el.matches('img')) { if (!el.hasAttribute('alt')) out.push(`picture without alt: ${el.getAttribute('src')}`); continue; }
        if (el.matches('button, a')) { if (!el.disabled && !has(el) && !el.innerText.trim() && ![...el.querySelectorAll('img')].some((i) => i.alt)) out.push(`button or link without a name: ${el.outerHTML.slice(0, 90)}`); continue; }
        if (!has(el) && ![...(el.labels ?? [])].some((l) => l.innerText.trim())) out.push(`field not tied to its label: ${el.tagName.toLowerCase()} "${near.trim().slice(0, 40)}"`);
    }
    return out;
}, inside);

/** Numbers, dates and codes of a table that do not stand under their heading. */
export const columns = (page) => page.evaluate(() => {
    const box = (el) => { const r = document.createRange(); r.selectNodeContents(el); return r.getBoundingClientRect(); };
    const out = new Set();
    for (const table of document.querySelectorAll('.tbl')) {
        const heads = [...(table.tHead?.rows[0]?.cells ?? [])];
        for (const row of table.tBodies[0]?.rows ?? []) if (row.cells.length === heads.length) for (const [i, cell] of [...row.cells].entries()) {
            if (!heads[i].innerText.trim() || !cell.innerText.trim() || !(cell.matches('.num, [dir=ltr]') || cell.querySelector('[dir=ltr]'))) continue;
            const a = box(heads[i]), b = box(cell);
            if (a.width && b.width && Math.abs(a.left - b.left) > 3 && Math.abs(a.right - b.right) > 3) out.add(`${heads[i].innerText.trim()}: ${cell.innerText.trim().split('\n')[0].slice(0, 25)}`);
        }
    }
    return [...out];
});

/** Texts that are too close to the colour behind them to be read (less than 3 to 1; pictures and gradients are left out). */
export const contrast = (page, least = 3) => page.evaluate((least) => {
    const paint = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const rgba = (c) => { paint.clearRect(0, 0, 1, 1); paint.fillStyle = c; paint.fillRect(0, 0, 1, 1); const [r, g, b, a] = paint.getImageData(0, 0, 1, 1).data; return [r, g, b, a / 255]; };
    const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat(1);
    const light = (c) => { const [r, g, b] = c.map((v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
    const out = new Set(), walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n; (n = walk.nextNode());) {
        const el = n.parentElement;
        if (!n.textContent.trim() || el.closest('svg, script, style, option, .side') || !el.checkVisibility({ opacityProperty: true, visibilityProperty: true }) || !el.getBoundingClientRect().width) continue;
        const layers = []; let picture = false;
        for (let e = el; e; e = e.parentElement) { const s = getComputedStyle(e); if (s.backgroundImage !== 'none') { picture = true; break; } const c = rgba(s.backgroundColor); if (c[3] > 0) layers.push(c); if (c[3] === 1) break; }
        if (picture) continue;
        const under = layers.reverse().reduce((u, c) => over(c, u), [255, 255, 255, 1]), ink = over(rgba(getComputedStyle(el).color), under);
        const [a, b] = [light(ink), light(under)].sort((x, y) => y - x), ratio = (a + 0.05) / (b + 0.05);
        if (ratio < least) out.add(`${ratio.toFixed(1)} "${n.textContent.trim().slice(0, 30)}" (${[...el.classList].join('.') || el.tagName.toLowerCase()})`);
    }
    return [...out];
}, least);
