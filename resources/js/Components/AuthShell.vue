<script setup>
import { computed, onMounted, ref, watchEffect } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

/* Split sign-in screen: campus photo on one side, the form on the other. */
const page = usePage();
const { t } = useT();
const isAr = computed(() => page.props.locale === 'ar');
const theme = ref('light');

// Switching the language does not reload the page, so <html> follows it here, as ShellLayout does for the signed-in pages.
watchEffect(() => {
    document.documentElement.setAttribute('lang', page.props.locale);
    document.documentElement.setAttribute('dir', page.props.dir);
});

onMounted(() => {
    try { theme.value = localStorage.getItem('vero_theme') === 'dark' ? 'dark' : 'light'; } catch (e) { /* ignore */ }
    document.documentElement.setAttribute('data-theme', theme.value);
});

const setLang = (locale) => {
    if (locale !== page.props.locale) router.post('/locale', { locale }, { preserveScroll: true, preserveState: true });
};
const toggleTheme = () => {
    theme.value = theme.value === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', theme.value);
    try { localStorage.setItem('vero_theme', theme.value); } catch (e) { /* ignore */ }
};
</script>

<template>
    <div id="login">
        <div class="login-grid">
            <div class="lg-art" style="--img:url('/images/login-bg.jpg')">
                <div class="lg-top">
                    <div class="k">Vero Clinics</div>
                    <h2>{{ t('login_headline_a') }} <em>{{ t('login_headline_b') }}</em></h2>
                    <div class="bar"></div>
                </div>
                <div class="lg-feats">
                    <span><Icon name="heart" size="sm" />{{ t('login_feat_clinical') }}</span>
                    <span><Icon name="book" size="sm" />{{ t('login_feat_accounting') }}</span>
                    <span><Icon name="globe" size="sm" />{{ t('login_feat_bilingual') }}</span>
                </div>
            </div>

            <div class="lg-side">
                <div class="lg-tools">
                    <div class="lang">
                        <button type="button" :class="{ on: !isAr }" @click="setLang('en')">EN</button>
                        <button type="button" :class="{ on: isAr }" @click="setLang('ar')">عربي</button>
                    </div>
                    <button class="ib" type="button" :aria-label="t('theme')" @click="toggleTheme"><Icon :name="theme === 'dark' ? 'sun' : 'moon'" /></button>
                </div>

                <div class="lg-form">
                    <img class="logo" :src="theme === 'dark' ? '/images/logo-light.png' : '/images/logo.png'" alt="Vero Clinic">
                    <slot />
                </div>
            </div>
        </div>
    </div>
</template>
