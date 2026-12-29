<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import AuthShell from '@/Components/AuthShell.vue';
import { useT } from '@/composables/useT';

defineOptions({ layout: null });
const props = defineProps({ status: String, email: String });

const { t } = useT();
const page = usePage();
const form = useForm({ email: props.email || '', code: '' });
const submit = () => form.post('/verify-email');
const resend = () => router.post('/verify-email/resend', { email: props.email || '' }, { preserveScroll: true });
</script>

<template>
    <Head :title="t('verify_email')" />
    <AuthShell>
        <img class="logo" src="/images/logo.png" alt="Vero Clinic">
        <h1>{{ t('verify_email') }}</h1>
        <p class="sub">{{ t('verify_sub', { email: email || '' }) }}</p>

        <div v-if="status" class="okmsg">{{ status }}</div>

        <form @submit.prevent="submit" novalidate>
            <label for="code">{{ t('verification_code') }}</label>
            <input id="code" v-model="form.code" class="inp" inputmode="numeric" autocomplete="one-time-code" dir="ltr" maxlength="10" autofocus required>
            <div v-if="form.errors.code" class="err" role="alert">{{ form.errors.code }}</div>
            <div v-if="page.props.errors?.email" class="err" role="alert">{{ page.props.errors.email }}</div>
            <button class="btn" type="submit" :disabled="form.processing">{{ t('verify') }}</button>
        </form>

        <div class="row-link"><button type="button" class="btn ghost sm" @click="resend">{{ t('resend_code') }}</button></div>
    </AuthShell>
</template>
