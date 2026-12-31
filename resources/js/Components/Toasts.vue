<script>
import { router } from '@inertiajs/vue3';
import { cameByBack } from '@/lib/cameBack';

// Back and Forward show a page as it was kept, with the message it had then: that one was read already
let kept = cameByBack();
window.addEventListener('popstate', () => (kept = true));
router.on('start', () => (kept = false));
</script>

<script setup>
import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';

/* Shows flash messages from the server (success / error / warning / info) for a few seconds, and the first reason why a form was refused:
   not every page has a place for it, and a Save that does nothing and says nothing looks like it worked. */
const page = usePage();
const msg = ref(null);
let timer;

const show = (kind, text, ms = 4200) => {
    msg.value = { kind, text };
    clearTimeout(timer);
    timer = setTimeout(() => (msg.value = null), Math.min(Math.max(ms, String(text).length * 60), 14000));      // a long one needs longer to read
};

watch(() => page.props.flash, (f) => {
    const kind = ['error', 'warning', 'success', 'info'].find((k) => f?.[k]);
    if (!kind || kept) return;
    show(kind, f[kind]);
}, { immediate: true, deep: true });
watch(() => page.props.errors, (e) => {
    const first = [Object.values(e ?? {})[0]].flat()[0];
    if (typeof first === 'string' && first && !kept && !page.props.flash?.error) show('error', first, 6500);
}, { immediate: true });
</script>

<template>
    <div id="toast" :class="{ on: msg }" role="status" aria-live="polite">
        <Icon :name="['error', 'warning'].includes(msg?.kind) ? 'alert' : 'check'" size="sm" />
        <span>{{ msg?.text }}</span>
    </div>
</template>
