<script setup>
import { computed, inject } from 'vue';
import { usePage } from '@inertiajs/vue3';

/* Why the server refused a field, under that field. `of` is the name the server knows it by ("amount", "lines.0.amount");
   the name of a list ("holidays") shows the first reason of its rows, and several names ("claim amount") show the first of them. */
const props = defineProps({ of: { type: String, required: true } });
const page = usePage();
const before = inject('refusedBefore', null);                        // a window does not repeat what was refused before it opened
const text = computed(() => {
    const errors = page.props.errors ?? {};
    const names = props.of.split(' ');
    const key = Object.keys(errors).find((k) => names.some((n) => k === n || k.startsWith(`${n}.`)));
    return key && page.props.errors !== before ? [errors[key]].flat()[0] : null;
});
</script>

<template>
    <div v-if="text" class="err">{{ text }}</div>
</template>
