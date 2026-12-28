<script setup>
defineProps({ title: String, subtitle: String });
</script>

<template>
    <div class="ph">
        <div>
            <h1>{{ title }}</h1>
            <p v-if="subtitle">{{ subtitle }}</p>
        </div>
        <div class="acts"><slot /></div>
    </div>
</template>
