/* Which entry of the side menu a page belongs to. Several entries can open one address with another tab (/statements, /statements?tab=bs). */
export function menuItem(nav, url) {
    const [path, query = ''] = url.split('?');
    const asked = new URLSearchParams(query);
    const items = nav.flatMap((g) => g.items).map((it) => { const [p, q = ''] = it.href.split('?'); return { it, p, q: [...new URLSearchParams(q)] }; });

    const here = items.filter((x) => x.p === path && x.q.every(([k, v]) => asked.get(k) === v)).sort((a, b) => b.q.length - a.q.length)[0];
    if (here) return here.it;
    if (path === '/auditor' || path.startsWith('/auditor/')) return items.find((x) => x.it.id === 'auditor')?.it ?? null;   // one entry for all its tabs

    // a page inside an entry: /invoices/12. When several entries share that address none of them is its name.
    const inside = items.filter((x) => path.startsWith(`${x.p}/`)).sort((a, b) => b.p.length - a.p.length);
    return inside.length && inside.filter((x) => x.p === inside[0].p).length === 1 ? inside[0].it : null;
}
