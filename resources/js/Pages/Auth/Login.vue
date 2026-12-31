<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import AuthShell from '@/Components/AuthShell.vue';
import { useT } from '@/composables/useT';

defineOptions({ layout: null });
defineProps({ canResetPassword: Boolean, status: String });

const page = usePage();
const { t } = useT();

const form = useForm({ email: '', password: '', remember: false, locale: page.props.locale });

// The second one is there for somebody signed out in the middle of work: the server sends the reason with the page.
const why = computed(() => (form.errors.needs_verification || page.props.errors?.needs_verification ? null : form.errors.email || page.props.errors?.email));

const submit = () => {
    form.locale = page.props.locale;
    form.post('/login', {
        onFinish: () => form.reset('password'),
        onError: (e) => { if (e.needs_verification) router.visit('/verify-email'); },
    });
};
</script>

<template>
    <Head :title="t('sign_in')" />
    <AuthShell>
        <h1>{{ t('welcome_back') }}</h1>
        <p class="sub">{{ t('sign_in_sub') }}</p>

        <div v-if="status" class="okmsg">{{ status }}</div>

        <form @submit.prevent="submit" novalidate>
            <label for="email">{{ t('email') }}</label>
            <input id="email" v-model="form.email" class="inp" type="email" autocomplete="username" dir="ltr" autofocus required>

            <label for="password">{{ t('password') }}</label>
            <input id="password" v-model="form.password" class="inp" type="password" autocomplete="current-password" dir="ltr" required>

            <div v-if="why" class="err" role="alert">{{ why }}</div>
            <div v-if="form.errors.password" class="err" role="alert">{{ form.errors.password }}</div>

            <div class="row-link">
                <label style="display:flex;align-items:center;gap:8px;margin:0;font-weight:500">
                    <input v-model="form.remember" type="checkbox"> {{ t('remember_me') }}
                </label>
                <Link v-if="canResetPassword" href="/forgot-password">{{ t('forgot_password') }}</Link>
            </div>

            <button class="btn" type="submit" :disabled="form.processing">{{ t('sign_in') }}</button>
        </form>
    </AuthShell>
</template>
