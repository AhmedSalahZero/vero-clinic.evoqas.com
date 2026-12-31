<script setup>
import { computed, watchEffect } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import Sidebar from '@/Components/Sidebar.vue';
import Topbar from '@/Components/Topbar.vue';
import Toasts from '@/Components/Toasts.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { useShell } from '@/composables/useShell';
import { fresh, loadAgain } from '@/lib/cameBack';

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
                    <template v-if="page.props.support.email || page.props.support.phone"> {{ t('sub_renew_contact') }}
                        <a v-if="page.props.support.email" :href="'mailto:' + page.props.support.email">{{ page.props.support.email }}</a>
                        <template v-if="page.props.support.email && page.props.support.phone"> · </template>
                        <a v-if="page.props.support.phone" :href="'tel:' + page.props.support.phone" dir="ltr">{{ page.props.support.phone }}</a></template></span>
            </div>

            <div v-if="fresh === 'failed' || fresh === 'gone'" class="note bad no-print stuck" role="alert" data-back>
                <Icon name="alert" size="sm" />
                <span>{{ t(fresh === 'gone' ? 'page_gone' : 'page_not_loaded') }}</span>
                <Link v-if="fresh === 'gone'" href="/dashboard" class="btn line sm">{{ t('back_to_dashboard') }}</Link>
                <button v-else type="button" class="btn line sm" @click="loadAgain">{{ t('try_again') }}</button>
            </div>

            <main class="page" :inert="fresh ? true : null"><slot /></main>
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

<style scoped>
/* after Back: locked until the page comes again. The delay keeps a quick answer from flickering */
.page[inert]{opacity:.55;transition:opacity .2s .4s}
.stuck{position:sticky;top:calc(var(--topH) + 8px);z-index:29;margin:16px 24px 0;align-items:center;flex-wrap:wrap}
.stuck span{flex:1;min-width:200px}
:root[data-acting] .stuck{top:calc(var(--topH) + var(--actH) + 8px)}
@media(max-width:700px){.stuck{margin:12px 16px 0}}
</style>
