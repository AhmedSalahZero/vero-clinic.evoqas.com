<script>
import { router, usePage } from '@inertiajs/vue3';

let saving = 0;
const isSave = (e) => e.detail.visit.method !== 'get';
router.on('start', (e) => { if (isSave(e)) saving++; });
router.on('finish', (e) => { if (isSave(e)) saving = Math.max(0, saving - 1); });

const openers = new WeakMap();   // a button inside a window → the button that opened that window
const stack = [];                // only the window on top answers the keyboard
</script>

<script setup>
import { onBeforeUnmount, onMounted, provide, ref, useId } from 'vue';

/* The dark layer behind a window (.mdl) and its keyboard: the cursor goes in, Tab stays in, Esc closes, and the cursor goes back where it was. */
const emit = defineEmits(['close']);
const root = ref(null);
const id = useId();
const me = {};
provide('refusedBefore', usePage().props.errors);
const opener = document.activeElement;
const above = opener?.closest('.mdl');
if (above) openers.set(opener, openers.get(above));

const stops = (inside = '') => [...root.value.querySelectorAll(['a[href]', 'button', 'input', 'select', 'textarea', '[tabindex]'].map((s) => `${inside} ${s}`).join())]
    .filter((e) => !e.disabled && e.type !== 'hidden' && e.tabIndex >= 0 && (e.checkVisibility?.() ?? true));

const onKey = (e) => {
    if (stack.at(-1) !== me) return;
    if (e.key === 'Escape' && !e.isComposing && !saving) emit('close');
    if (e.key !== 'Tab') return;
    const all = stops(), at = all.indexOf(document.activeElement), lost = !root.value.contains(document.activeElement);
    if (lost || at === (e.shiftKey ? 0 : all.length - 1) || (e.shiftKey && document.activeElement?.matches('.mdl'))) { e.preventDefault(); (e.shiftKey ? all.at(-1) : all[0])?.focus(); }
};

onMounted(() => {
    const box = root.value.querySelector('.mdl'), title = box.querySelector('h3');
    title.id ||= id;
    for (const [k, v] of Object.entries({ role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': title.id, tabindex: '-1' })) box.setAttribute(k, v);
    openers.set(box, opener);
    stack.push(me);
    document.addEventListener('keydown', onKey);
    (stops('.mc').find((e) => e.matches('input, select, textarea')) ?? box).focus({ preventScroll: true });
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKey);
    stack.splice(stack.indexOf(me), 1);
    let back = opener;
    while (back && !back.isConnected) back = openers.get(back);
    back?.focus({ preventScroll: true });
});
</script>

<template>
    <div ref="root" class="mb-back" @click.self="emit('close')"><slot /></div>
</template>
