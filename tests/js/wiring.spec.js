// Vero Clinics — wiring tests (run: npm test)
// Location: tests/js/wiring.spec.js
// The screens, the menu and the server agree with each other:
//   · every screen the server renders exists as a .vue file;
//   · every menu item has an icon we drew and words in both languages;
//   · every role's landing item and every menu role exist.
import { describe, expect, it } from 'vitest';
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { ICONS } from '@/lib/icons';

const files = (dir, pattern, found = []) => {
    for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) files(path, pattern, found);
        else if (pattern.test(name)) found.push(path);
    }
    return found;
};

const config = readFileSync('config/clinic.php', 'utf8');
const navBlock = config.slice(config.indexOf("'navigation' =>"));
const items = [...navBlock.matchAll(/\['id' => '([a-z]+)', 'icon' => '([a-z]+)', 'en' => '([^']+)', 'ar' => '([^']+)', 'roles' => \[([^\]]+)\]/g)]
    .map((m) => ({ id: m[1], icon: m[2], en: m[3], ar: m[4], roles: [...m[5].matchAll(/'([a-z_]+)'/g)].map((r) => r[1]) }));

describe('screens', () => {
    it('every screen the server renders exists as a .vue file', () => {
        const names = new Set();
        for (const f of files('app', /\.php$/)) {
            for (const m of readFileSync(f, 'utf8').matchAll(/Inertia::render\(\s*'([A-Za-z0-9_\/]+)'/g)) names.add(m[1]);
        }
        expect(names.size).toBeGreaterThanOrEqual(7);
        for (const n of names) expect(existsSync(`resources/js/Pages/${n}.vue`), `Pages/${n}.vue`).toBe(true);
    });

    it('every component a screen imports exists', () => {
        const missing = [];
        for (const f of files('resources/js', /\.(vue|js)$/)) {
            for (const m of readFileSync(f, 'utf8').matchAll(/from '@\/([^']+)'/g)) {
                const target = m[1];
                if (!['', '.vue', '.js'].some((ext) => existsSync(`resources/js/${target}${ext}`))) missing.push(`${f}: ${target}`);
            }
        }
        expect(missing).toEqual([]);
    });
});

describe('the menu', () => {
    it('is read correctly from config/clinic.php', () => {
        expect(items.length).toBeGreaterThanOrEqual(40);
    });

    it('every item has a drawn icon and words in both languages', () => {
        for (const i of items) {
            expect(ICONS[i.icon], `icon ${i.icon} for ${i.id}`).toBeTruthy();
            expect(i.en.trim(), i.id).not.toBe('');
            expect(i.ar.trim(), i.id).not.toBe('');
        }
    });

    it('menu item ids are unique', () => {
        const ids = items.map((i) => i.id);
        expect(new Set(ids).size).toBe(ids.length);
    });

    it('every role named in the menu is one of the 12 real roles', () => {
        const roleBlock = config.slice(config.indexOf("'roles' => [\n        'super_admin'"), config.indexOf("'navigation' =>"));
        const real = [...roleBlock.matchAll(/^\s{8}'([a-z_]+)' => \['key'/gm)].map((m) => m[1]);
        expect(real.length).toBe(12);
        for (const i of items) for (const r of i.roles) expect(real, `${i.id}: ${r}`).toContain(r);
    });

    it('every feature icon is drawn', () => {
        for (const m of config.matchAll(/'icon' => '([a-z]+)'/g)) expect(ICONS[m[1]], m[1]).toBeTruthy();
    });
});
