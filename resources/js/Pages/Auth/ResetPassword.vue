<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AuthShell from '@/Components/AuthShell.vue';
import { useT } from '@/composables/useT';

defineOptions({ layout: null });
const props = defineProps({ email: String, token: String });

const { t } = useT();
const form = useForm({ token: props.token, email: props.email, password: '', password_confirmation: '' });
const submit = () => form.post('/reset-password', { onFinish: () => form.reset('password', 'password_confirmation') });
</script>

<template>
    <Head :title="t('reset_password')" />
    <AuthShell>
        <img class="logo" src="/images/logo.png" alt="Vero Clinic">
        <h1>{{ t('reset_password') }}</h1>
        <p class="sub">{{ t('reset_sub') }}</p>

        <form @submit.prevent="submit" novalidate>
            <label for="email">{{ t('email') }}</label>
            <input id="email" v-model="form.email" class="inp" type="email" dir="ltr" required>
            <div v-if="form.errors.email" class="err" role="alert">{{ form.errors.email }}</div>

            <label for="password">{{ t('new_password') }}</label>
            <input id="password" v-model="form.password" class="inp" type="password" autocomplete="new-password" dir="ltr" required>
            <div v-if="form.errors.password" class="err" role="alert">{{ form.errors.password }}</div>

            <label for="pc">{{ t('confirm_password') }}</label>
            <input id="pc" v-model="form.password_confirmation" class="inp" type="password" autocomplete="new-password" dir="ltr" required>

            <button class="btn" type="submit" :disabled="form.processing">{{ t('reset_password') }}</button>
        </form>
    </AuthShell>
</template>
