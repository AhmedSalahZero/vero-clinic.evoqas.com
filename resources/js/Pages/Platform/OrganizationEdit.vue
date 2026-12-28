<script setup>
// "Edit organization" is the same full page as "New organization", filled in with the saved values.
import OrganizationCreate from '@/Pages/Platform/OrganizationCreate.vue';
defineProps({ company: Object, admin: Object, active_users: Number, currency_locked: Boolean, features: Array, presets: Object, default_end: String, needs_password: Boolean });
</script>

<template>
    <OrganizationCreate v-bind="$props" />
</template>
