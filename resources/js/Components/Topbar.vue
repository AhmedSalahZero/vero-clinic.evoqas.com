<script setup>
import { computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import Popover from '@/Components/Popover.vue';
import { menuItem } from '@/lib/menu';
import { useT } from '@/composables/useT';
import { useShell } from '@/composables/useShell';

const page = usePage();
const { t, tt, nm } = useT();
const { drawer } = useShell();

const user = computed(() => page.props.auth.user);
const isAr = computed(() => page.props.locale === 'ar');
const initials = computed(() => user.value.name.split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase());

const current = computed(() => {
    const it = menuItem(page.props.nav, page.url);
    if (it) return tt(it.en, it.ar);
    if (page.props.module) return tt(page.props.module.en, page.props.module.ar);
    return page.url.split('?')[0] === '/dashboard' ? t('dashboard') : '';
});

const setLanguage = (language) => {
    if (language === page.props.locale) return;
    router.post('/preferences', { language }, { preserveScroll: true, preserveState: true });
};
const toggleTheme = () => {
    const theme = user.value.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', theme);
    router.post('/preferences', { theme }, { preserveScroll: true, preserveState: true });
};
const setBranch = (id) => router.post('/branch', { branch_id: id }, { preserveScroll: true });
const logout = () => router.post('/logout');

const branchLabel = computed(() => {
    const b = page.props.branches;
    if (!b.current) return t('all_branches');
    const f = b.list.find((x) => x.id === b.current);
    return f ? nm(f) : t('all_branches');
});
</script>

<template>
    <header class="top">
        <button class="ib menu-btn" type="button" :aria-label="t('main_menu')" @click="drawer = !drawer"><Icon name="menu" /></button>

        <div class="crumb">
            <span class="x">{{ user.company ? tt(user.company.name, user.company.name_ar) : 'Vero Clinics' }}</span>
            <template v-if="current">
                <Icon name="chevr" size="sm" class="x flip" />
                <b>{{ current }}</b>
            </template>
        </div>

        <span class="sp"></span>

        <Popover v-if="page.props.branches.switchable">
            <template #trigger="{ toggle }">
                <button class="btn line sm" type="button" @click.stop="toggle"><Icon name="building" size="sm" /> {{ branchLabel }} <Icon name="chevd" size="sm" /></button>
            </template>
            <div class="hd">{{ t('branch') }}</div>
            <button class="it" :class="{ on: !page.props.branches.current }" @click="setBranch(0)"><Icon name="layers" size="sm" />{{ t('all_branches_consolidated') }}</button>
            <button v-for="b in page.props.branches.list" :key="b.id" class="it" :class="{ on: page.props.branches.current === b.id }" @click="setBranch(b.id)">
                <Icon name="building" size="sm" />{{ nm(b) }}
            </button>
        </Popover>

        <div class="lang" role="group" :aria-label="t('language')">
            <button type="button" :class="{ on: !isAr }" @click="setLanguage('en')">EN</button>
            <button type="button" :class="{ on: isAr }" @click="setLanguage('ar')">عربي</button>
        </div>

        <button class="ib" type="button" :aria-label="t('theme')" :title="t('theme')" @click="toggleTheme">
            <Icon :name="user.theme === 'dark' ? 'sun' : 'moon'" />
        </button>

        <Popover>
            <template #trigger="{ toggle }">
                <button class="user" type="button" @click.stop="toggle">
                    <span class="av">{{ initials }}</span>
                    <span><div class="n">{{ user.name }}</div><div class="r">{{ tt(user.role_en, user.role_ar) }}</div></span>
                    <Icon name="chevd" size="sm" />
                </button>
            </template>
            <div class="hd">{{ user.email }}</div>
            <button class="it" @click="logout"><Icon name="logout" size="sm" />{{ t('sign_out') }}</button>
        </Popover>
    </header>
</template>
