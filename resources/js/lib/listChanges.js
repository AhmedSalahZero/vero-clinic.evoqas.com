const copy = (rows) => JSON.parse(JSON.stringify(rows));
const changed = (a, b) => Object.keys({ ...a, ...b }).filter((k) => JSON.stringify(a[k]) !== JSON.stringify(b[k]));

/** What this person changed in a list that others may change too. Rows are { key: value }. One request at a time: touched() before it, saved() only after it was answered well. */
export function listChanges(rows) {
    let base = copy(rows), sent = base;
    let added = [];           // by the request on its way
    const open = new Set();   // kept after a lost answer: the server may have taken the rows

    return {
        touched(now) { sent = copy(now); added = changed(base, sent).filter((k) => !open.has(k)); added.forEach((k) => open.add(k)); return [...open]; },
        /** The server took nothing of this request: what it alone named is named again only while it still differs. */
        refused() { added.forEach((k) => open.delete(k)); added = []; },
        /** `taken`: the rows of the answer, only when the screen shows them now. */
        saved(taken) { base = taken ? copy(taken) : sent; open.clear(); },
        accepted: () => copy(base),
    };
}
