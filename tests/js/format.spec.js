// Vero Clinics — number formatting tests (run: npm test)
// Location: tests/js/format.spec.js
// One shared formatter replaced 18 copies. These tests pin down how every amount on every screen is written.
import { describe, expect, it } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { compact, money, moneyAbs, percentOf } from '@/lib/format';

describe('money', () => {
    it('adds thousands commas and keeps at most two decimals', () => {
        expect(money(1234567.891)).toBe('1,234,567.89');
        expect(money(1234.5)).toBe('1,234.5');
        expect(money(12000)).toBe('12,000');
        expect(money(0.1 + 0.2)).toBe('0.3');
    });

    it('always uses Western digits and a plain minus sign', () => {
        expect(money(-1250)).toBe('-1,250');
        expect(/^[0-9,.\-]+$/.test(money(-9876543.21))).toBe(true);
    });

    it('never shows "-0"', () => {
        expect(money(-0)).toBe('0');
        expect(money(-0.001)).toBe('0');
        expect(money(-0.004)).toBe('0');
    });

    it('shows 0 for no value or nonsense, never "NaN"', () => {
        for (const v of [null, undefined, '', 'abc', NaN, Infinity]) expect(money(v), String(v)).toBe('0');
    });

    it('accepts numbers that arrive as text from the server', () => {
        expect(money('1500.50')).toBe('1,500.5');
    });
});

describe('moneyAbs', () => {
    it('shows the size of an amount without its sign', () => {
        expect(moneyAbs(-250)).toBe('250');
        expect(moneyAbs(250)).toBe('250');
        expect(moneyAbs(null)).toBe('0');
    });
});

describe('percentOf', () => {
    it('works out the share, rounded, never above 100', () => {
        expect(percentOf(3, 10)).toBe(30);
        expect(percentOf(1, 3)).toBe(33);
        expect(percentOf(12, 10)).toBe(100);
    });

    it('is 0 when there is no limit or no value', () => {
        expect(percentOf(5, 0)).toBe(0);
        expect(percentOf(5, null)).toBe(0);
        expect(percentOf(undefined, 10)).toBe(0);
    });
});

describe('compact', () => {
    it('shortens big numbers for small tiles', () => {
        expect(compact(1250000)).toBe('1.3M');
        expect(compact(1500)).toBe('1.5K');
        expect(compact(950)).toBe('950');
        expect(compact(null)).toBe('0');
    });
});

describe('no screen keeps its own copy', () => {
    it('the screens never build their own number formatter', () => {
        const found = [];
        const walk = (dir) => {
            for (const name of readdirSync(dir)) {
                const path = join(dir, name);
                if (statSync(path).isDirectory()) walk(path);
                else if (/\.(vue|js)$/.test(name) && !path.replace(/\\/g, '/').endsWith('lib/format.js') && /Intl\.NumberFormat/.test(readFileSync(path, 'utf8'))) found.push(path);
            }
        };
        walk('resources/js');
        expect(found).toEqual([]);
    });
});
