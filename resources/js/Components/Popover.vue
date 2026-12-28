<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

/* A small dropdown anchored to its trigger. Closes on outside click or Esc. */
defineProps({ align: { type: String, default: 'end' } });
const open = ref(false);
const root = ref(null);

const onDoc = (e) => { if (root.value && !root.value.contains(e.target)) open.value = false; };
const onKey = (e) => { if (e.key === 'Escape') open.value = false; };
onMounted(() => { document.addEventListener('click', onDoc); document.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { document.removeEventListener('click', onDoc); document.removeEventListener('keydown', onKey); });

</script>

<template>
    <div ref="root" style="position:relative">
        <slot name="trigger" :open="open" :toggle="() => (open = !open)" />
        <div v-if="open" class="pop" :style="align === 'end' ? 'inset-inline-end:0;top:calc(100% + 8px)' : 'inset-inline-start:0;top:calc(100% + 8px)'"
             @click="open = false">
            <slot />
        </div>
    </div>
</template>
