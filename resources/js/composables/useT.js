import { usePage } from '@inertiajs/vue3';

/**
 * Language helpers.
 *   t('key')            a string from lang/{en,ar}/ui.php for the current language
 *   tt('English','عربي') pick by language (for menu labels and data that carry both)
 *   nm(obj)             obj.name in the current language (falls back to English)
 */
export function useT() {
    const page = usePage();

    const isAr = () => page.props.locale === 'ar';

    const t = (key, vars = {}) => {
        let s = page.props.ui?.[key] ?? key;
        for (const [k, v] of Object.entries(vars)) s = s.replaceAll(`:${k}`, v);
        return s;
    };

    const tt = (en, ar) => (isAr() && ar ? ar : en);
    const nm = (o, k = 'name') => (isAr() && o?.[`${k}_ar`]) || o?.[k] || '';
    const label = (o) => (isAr() ? o.ar || o.en : o.en);
    // A person's name in the current language, falling back to the other one (a patient may have only one name).
    const pn = (o) => (isAr() ? o?.name_ar || o?.name : o?.name || o?.name_ar) || '';

    return { t, tt, nm, pn, label, isAr };
}
