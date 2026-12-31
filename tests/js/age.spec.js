// Vero Clinics — the age of a patient in words, and the drugs of a prescription by name (run: npm test)
// Location: tests/js/age.spec.js
import { describe, expect, it } from 'vitest';
import { ageShort, ageText } from '@/lib/age';
import { byDrug, strip } from '@/lib/drugRows';
import { ui } from './helpers.js';

const say = (lang) => (key, vars = {}) => Object.entries(vars).reduce((text, [k, v]) => text.replace(`:${k}`, v), ui[lang][key] ?? key);
const baby = (n, unit) => ({ age: 0, age_in: { n, unit } });

describe('the age in words', () => {
    it('is years, months or days', () => {
        const en = say('en');
        expect(ageText(en, { age: 47, age_in: { n: 47, unit: 'year' } })).toBe(`47 ${ui.en.pt_years}`);
        expect([ageText(en, baby(1, 'year')), ageText(en, baby(3, 'month')), ageText(en, baby(1, 'month')), ageText(en, baby(12, 'day')), ageText(en, baby(1, 'day')), ageText(en, baby(0, 'day'))])
            .toEqual([ui.en.pt_age_year, '3 months', ui.en.pt_age_month, '12 days', ui.en.pt_age_day, ui.en.pt_age_newborn]);
        const ar = (n, unit) => ageText(say('ar'), baby(n, unit));
        expect([ar(2, 'month'), ar(3, 'month'), ar(10, 'month'), ar(11, 'month'), ar(2, 'day'), ar(5, 'day'), ar(12, 'day')])
            .toEqual(['شهران', '3 أشهر', '10 أشهر', '11 شهرًا', 'يومان', '5 أيام', '12 يومًا']);
    });

    it('is empty without a date of birth, and falls back to the number of years', () => {
        expect(ageText(say('en'), { age: null, age_in: null })).toBe('');
        expect(ageText(say('en'), { age: 47 })).toBe(`47 ${ui.en.pt_years}`);
        expect([ageShort(say('en'), { age: 47 }), ageShort(say('en'), { age: null }), ageShort(say('en'), baby(3, 'month'))]).toEqual([47, '', '3 months']);
    });
});

describe('the drugs by name', () => {
    it('numbers the same drug twice, and ignores what is not seen at both ends', () => {
        expect(Object.keys(byDrug([{ drug: 'Prednisolone' }, { drug: ' Prednisolone\u200F' }, { drug: 'constructor' }]))).toEqual(['Prednisolone#1', 'Prednisolone#2', 'constructor#1']);
        expect(strip('\u200E\u061C بنادول\u200Dx \uFEFF')).toBe('بنادول\u200Dx');
        expect(strip(null)).toBe('');
    });
});
