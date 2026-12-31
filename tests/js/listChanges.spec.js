// Vero Clinics — what one person changed in a list that others change too (run: npm test)
// Location: tests/js/listChanges.spec.js
// The server writes only the rows named here. A row that was changed here and is not named is lost, a row of somebody else that is named is overwritten.
import { describe, expect, it } from 'vitest';
import { listChanges } from '@/lib/listChanges';

describe('the rows this person changed', () => {
    it('names a row that was added, changed or removed, and nothing else', () => {
        const list = listChanges({ 1: 1, 2: 1, 3: 1 });
        expect(list.touched({ 1: 1, 2: 1, 3: 1 })).toEqual([]);
        expect(list.touched({ 1: 1, 2: 4, 9: 1 }).sort()).toEqual(['2', '3', '9']);
    });

    it('starts again after a good answer', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 1, 2: 1 });
        list.saved();
        expect(list.touched({ 1: 1, 2: 1 })).toEqual([]);
        expect(list.touched({ 1: 1 })).toEqual(['2']);
    });

    it('the answer was lost, then the row is removed: it is still named, the server may have it', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 1, 2: 1 });
        expect(list.touched({ 1: 1 })).toEqual(['2']);
    });

    it('the answer was lost, then the old quantity again: it is still named', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 5 });
        expect(list.touched({ 1: 1 })).toEqual(['1']);
    });

    it('a row changed while the save was on its way goes with the next save', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 1, 2: 1 });
        list.saved();                                                 // the screen kept its newer rows
        expect(list.touched({ 1: 1, 2: 3, 3: 1 }).sort()).toEqual(['2', '3']);
    });

    it('an answer the screen shows is the new start, with the row somebody else added', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 1, 3: 1 });
        list.saved({ 1: 1, 2: 1, 3: 1 });
        expect(list.accepted()).toEqual({ 1: 1, 2: 1, 3: 1 });
        expect(list.touched({ 1: 1, 2: 1, 3: 1 })).toEqual([]);
        expect(list.touched({ 1: 1, 3: 1 })).toEqual(['2']);
    });

    it('an answer the screen did not take does not make the row of somebody else look removed here', () => {
        const list = listChanges({ 1: 1 });
        list.touched({ 1: 1, 3: 1 });
        list.saved();                                                 // the answer also held row 2
        expect(list.touched({ 1: 1, 3: 2 })).toEqual(['3']);
    });

    it('remembers a copy: a row changed in place later is seen, also inside the row', () => {
        const rows = { 'Prednisolone#1': { dose: '40 mg' }, 'Prednisolone#2': { dose: '20 mg' } };
        const list = listChanges(rows);
        rows['Prednisolone#2'].dose = '10 mg';
        expect(list.touched(rows)).toEqual(['Prednisolone#2']);
        list.accepted()['Prednisolone#1'].dose = 'x';
        expect(list.accepted()['Prednisolone#1'].dose).toBe('40 mg');
    });

    it('a refused save leaves the last accepted rows to go back to', () => {
        const list = listChanges({ 7: 1 });
        list.touched({});
        expect(list.accepted()).toEqual({ 7: 1 });
    });

    it('a refused choice that is taken back is not named any more, one whose answer was lost before is', () => {
        const list = listChanges({ a: 1, b: 1 });
        list.touched({ a: 2, b: 1 });                                 // the answer was lost
        list.touched({ a: 2, b: 5 });
        list.refused();
        expect(list.touched({ a: 1, b: 1 })).toEqual(['a']);
        expect(list.touched({ a: 1, b: 5 }).sort()).toEqual(['a', 'b']);
    });
});
