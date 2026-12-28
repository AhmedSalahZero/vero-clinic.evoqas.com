<script setup>
defineProps({ title: String, sub: String, acc: String, pad0: Boolean });
</script>

<template>
    <section class="card" :class="{ pad0 }" :style="acc ? `--acc:var(--${acc})` : null">
        <div v-if="title" class="ch"><h3>{{ title }}</h3><span v-if="sub" class="sub">{{ sub }}</span><span class="sp"></span><slot name="acts" /></div>
        <slot />
    </section>
</template>
