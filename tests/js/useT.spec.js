// Vero Clinics — language helper tests (run: npm test)
// Location: tests/js/useT.spec.js
import { beforeEach, describe, expect, it, vi } from 'vitest';

let props;
vi.mock('@inertiajs/vue3', () => ({ usePage: () => ({ props }) }));

const { useT } = await import('@/composables/useT');

beforeEach(() => {
    props = { locale: 'en', ui: { hello: 'Hello', welcome: 'Welcome, :name', hello_ar_only: 'مرحبا' } };
});

describe('t()', () => {
    it('finds a word, and shows the key itself when it is missing', () => {
        expect(useT().t('hello')).toBe('Hello');
        expect(useT().t('no_such_word')).toBe('no_such_word');
    });

    it('fills :placeholders', () => {
        expect(useT().t('welcome', { name: 'Mona' })).toBe('Welcome, Mona');
    });
});

describe('tt() and nm()', () => {
    it('tt picks by language, and falls back to English when Arabic is empty', () => {
        expect(useT().tt('Patients', 'المرضى')).toBe('Patients');
        props.locale = 'ar';
        expect(useT().tt('Patients', 'المرضى')).toBe('المرضى');
        expect(useT().tt('Patients', '')).toBe('Patients');
    });

    it('nm reads name / name_ar', () => {
        const clinic = { name: 'Vero Clinic Group', name_ar: 'مجموعة فيرو الطبية' };
        expect(useT().nm(clinic)).toBe('Vero Clinic Group');
        props.locale = 'ar';
        expect(useT().nm(clinic)).toBe('مجموعة فيرو الطبية');
        expect(useT().nm({ name: 'Main' })).toBe('Main');
        expect(useT().nm(null)).toBe('');
    });
});

describe('isAr()', () => {
    it('follows the language the server sent', () => {
        expect(useT().isAr()).toBe(false);
        props.locale = 'ar';
        expect(useT().isAr()).toBe(true);
    });
});
