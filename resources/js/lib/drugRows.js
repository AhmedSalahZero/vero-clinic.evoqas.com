/* The rows of a prescription by drug, named the way the server names them (VisitController::byDrug). */

// What Laravel takes off both ends of every text it receives: spaces, and marks that are not seen, as the direction marks that come with a copied Arabic text (Str::INVISIBLE_CHARACTERS).
const NOT_SEEN = '[\\t-\\r\\0 \\u00A0\\u00AD\\u034F\\u061C\\u115F\\u1160\\u17B4\\u17B5\\u180E\\u2000-\\u200F\\u202F\\u205F-\\u2065\\u206A-\\u206F\\u3000\\u2800\\u3164\\uFEFF\\uFFA0\\u{1D159}\\u{1D173}-\\u{1D17A}\\u{E0020}]+';
const ENDS = new RegExp(`^${NOT_SEEN}|${NOT_SEEN}$`, 'gu');
export const strip = (text) => String(text ?? '').replace(ENDS, '');

/** { 'Prednisolone#1': row, 'Prednisolone#2': row }: a taper has the same drug twice. */
export function byDrug(rows) {
    const seen = {};
    return Object.fromEntries(rows.map((r) => { const name = strip(r.drug); seen[`${name}#`] = (seen[`${name}#`] ?? 0) + 1; return [`${name}#${seen[`${name}#`]}`, r]; }));
}
