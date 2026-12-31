import { ref } from 'vue';
import { router } from '@inertiajs/vue3';

/* Back and Forward show a page as it was first sent, without what was saved on it since. So it is opened again from the server,
   and ShellLayout keeps it locked until the answer. Imported by app.js: after a reload elsewhere, Back can open a page whose own file is not loaded yet. */

const WAIT = 20000;
export const cameByBack = () => performance.getEntriesByType?.('navigation')[0]?.type === 'back_forward';

/** '' = ready to work on, 'loading', 'failed' = no answer, 'gone' = the server refuses the page (404, 403). */
export const fresh = ref('');

let back = cameByBack(), answer = '', timer;

export const loadAgain = () => { back = true; router.visit(window.location.href, { replace: true, preserveScroll: true, preserveState: false }); };

window.addEventListener('popstate', (e) => (back = e.state !== null));   // null: only the # of the address changed
window.addEventListener('pageshow', (e) => e.persisted && loadAgain());
router.on('navigate', () => { if (back) loadAgain(); else fresh.value = ''; });

// Any request for a whole page counts, not only ours: Inertia opens a page without a kept copy by itself, and the menu and the language button stay usable.
router.on('before', ({ detail: { visit } }) => { if (!visit.async && (back || fresh.value)) visit.preserveState = false; });
router.on('start', ({ detail: { visit } }) => {
    if (visit.async) return;
    if (back || fresh.value) fresh.value = 'loading';
    back = false;
    answer = '';
    clearTimeout(timer);
    timer = setTimeout(() => { if (fresh.value === 'loading') fresh.value = 'failed'; }, WAIT);
});
const came = () => { answer = 'came'; };
router.on('success', came);
router.on('error', came);                                             // the page came, with the reasons of a refused form
const lost = (kind) => { if (!fresh.value) return true; answer = kind; return false; };   // false: our own words, not the error window of Inertia
router.on('invalid', ({ detail: { response } }) => lost([403, 404].includes(response.status) ? 'gone' : 'failed'));
router.on('exception', () => lost('failed'));
router.on('finish', ({ detail: { visit } }) => {
    if (visit.async || visit.cancelled || visit.interrupted || !answer) return;   // no answer at all: a new version of the app, the browser loads the page itself
    if (fresh.value) fresh.value = answer === 'came' ? '' : answer;
});
