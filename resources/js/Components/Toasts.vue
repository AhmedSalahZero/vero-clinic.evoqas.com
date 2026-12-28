<script setup>
import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';

/* Shows flash messages from the server (success / error / warning / info) for a few seconds. */
const page = usePage();
const msg = ref(null);
let timer;

watch(() => page.props.flash, (f) => {
    const kind = ['error', 'warning', 'success', 'info'].find((k) => f?.[k]);
    if (!kind) return;
    msg.value = { kind, text: f[kind] };
    clearTimeout(timer);
    timer = setTimeout(() => (msg.value = null), 4200);
}, { immediate: true, deep: true });
</script>

<template>
    <div id="toast" :class="{ on: msg }" role="status" aria-live="polite">
        <Icon :name="msg?.kind === 'error' ? 'alert' : 'check'" size="sm" />
        <span>{{ msg?.text }}</span>
    </div>
</template>
