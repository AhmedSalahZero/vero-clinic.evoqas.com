<script setup>
import { computed, watchEffect } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import Sidebar from '@/Components/Sidebar.vue';
import Topbar from '@/Components/Topbar.vue';
import Toasts from '@/Components/Toasts.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { useShell } from '@/composables/useShell';

const page = usePage();
const { t, tt } = useT();
const { drawer } = useShell();

// Keep <html> in step with the language and theme the server says (switching language flips RTL instantly).
watchEffect(() => {
    const d = document.documentElement;
    d.setAttribute('lang', page.props.locale);
    d.setAttribute('dir', page.props.dir);
    const theme = page.props.auth.user?.theme;
    if (theme) d.setAttribute('data-theme', theme);
    // While the Super Admin is inside an organization a bar sits on top; the sidebar and top bar make room for it.
    if (page.props.impersonating) d.setAttribute('data-acting', ''); else d.removeAttribute('data-acting');
});

const exitOrg = () => router.post('/exit-organization');

// Bottom bar on phones: the first four menu items + "More" (opens the drawer).
const quick = computed(() => page.props.nav.flatMap((g) => g.items).slice(0, 4));
const isOn = (href) => page.url.split('?')[0] === href;
</script>

<template>
    <div v-if="page.props.impersonating" class="actbar" role="status">
        <Icon name="lock" size="sm" />
        <div class="msg">
            <b>{{ t('acting_in', { org: tt(page.props.impersonating.company, page.props.impersonating.company_ar) }) }}</b>
            <span>{{ t('acting_hint') }}
                <template v-if="page.props.impersonating.suspended"> {{ t('acting_suspended') }}</template>
                <template v-else-if="page.props.impersonating.expired"> {{ t('acting_expired') }}</template></span>
        </div>
        <button class="btn sm actexit" type="button" @click="exitOrg">{{ t('exit_org') }}</button>
    </div>

    <div class="shell">
        <Sidebar />
        <div v-if="drawer" class="scrim" @click="drawer = false"></div>

        <div class="main">
            <Topbar />

            <div v-if="page.props.auth.user.company?.sub_expiring" class="note" style="margin:16px 24px 0">
                <Icon name="alert" size="sm" />
                <span>{{ page.props.auth.user.company.sub_days_left > 0
                    ? t('sub_ending', { days: page.props.auth.user.company.sub_days_left, date: page.props.auth.user.company.sub_ends_at })
                    : t('sub_ends_today') }}
                    <a v-if="page.props.support.email" :href="'mailto:' + page.props.support.email">{{ page.props.support.email }}</a></span>
            </div>

            <main class="page"><slot /></main>
        </div>

        <nav class="bnav" :aria-label="t('main_menu')">
            <Link v-for="it in quick" :key="it.id" :href="it.href" as="button" :class="{ on: isOn(it.href) }">
                <Icon :name="it.icon" /><span>{{ tt(it.en, it.ar) }}</span>
            </Link>
            <button type="button" @click="drawer = !drawer"><Icon name="menu" /><span>{{ t('more') }}</span></button>
        </nav>

        <Toasts />
    </div>
</template>
