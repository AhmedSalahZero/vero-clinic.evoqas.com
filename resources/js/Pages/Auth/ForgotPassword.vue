<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthShell from '@/Components/AuthShell.vue';
import { useT } from '@/composables/useT';

defineOptions({ layout: null });
defineProps({ status: String });

const { t } = useT();
const form = useForm({ email: '' });
const submit = () => form.post('/forgot-password');
</script>

<template>
    <Head :title="t('forgot_password')" />
    <AuthShell>
        <img class="logo" src="/images/logo.png" alt="Vero Clinic">
        <h1>{{ t('forgot_password') }}</h1>
        <p class="sub">{{ t('forgot_sub') }}</p>

        <div v-if="status" class="okmsg">{{ status }}</div>

        <form @submit.prevent="submit" novalidate>
            <label for="email">{{ t('email') }}</label>
            <input id="email" v-model="form.email" class="inp" type="email" dir="ltr" autofocus required>
            <div v-if="form.errors.email" class="err" role="alert">{{ form.errors.email }}</div>
            <button class="btn" type="submit" :disabled="form.processing">{{ t('send_reset_link') }}</button>
        </form>

        <div class="row-link"><Link href="/login">{{ t('back_to_sign_in') }}</Link></div>
    </AuthShell>
</template>
