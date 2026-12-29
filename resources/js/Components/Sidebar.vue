<script setup>
import { ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import { menuItem } from '@/lib/menu';
import { useT } from '@/composables/useT';
import { useShell } from '@/composables/useShell';

const page = usePage();
const { t, tt, nm } = useT();
const { collapsed, drawer, toggle } = useShell();

const tip = ref(null); // { text, y, x } while hovering an icon in the collapsed rail

const pathOf = (url) => url.split('?')[0];
const isOn = (it) => menuItem(page.props.nav, page.url)?.id === it.id && (it.id === 'auditor' || pathOf(page.url) === pathOf(it.href));

const showTip = (e, text) => {
    if (!collapsed.value || window.innerWidth <= 1000) return;
    const r = e.currentTarget.getBoundingClientRect();
    const rtl = page.props.dir === 'rtl';
    tip.value = { text, y: r.top + r.height / 2, x: rtl ? undefined : r.right + 12, r: rtl ? window.innerWidth - r.left + 12 : undefined };
};
const hideTip = () => (tip.value = null);

const company = () => page.props.auth.user.company;
const orgName = () => (company() ? tt(company().name, company().name_ar) : tt('Vero Clinics platform', 'منصة فيرو كلينيكس'));
const orgSub = () => {
    const n = page.props.branches?.list?.length ?? 0;
    return company() ? `${n} ${n === 1 ? t('branch') : t('branches')} · ${company().currency}` : t('platform_owner');
};
</script>

<template>
    <aside class="side">
        <button class="side-toggle" type="button" :aria-label="collapsed ? t('expand_menu') : t('collapse_menu')"
                :title="collapsed ? t('expand_menu') : t('collapse_menu')" @click="toggle(); hideTip()">
            <Icon name="chevl" />
        </button>

        <div class="brand">
            <Link href="/dashboard" class="logo" aria-label="Vero Clinic">
                <img class="full" src="/images/logo-light.png" alt="Vero Clinic">
                <img class="mark" src="/images/logo-mark-light.png" alt="">
            </Link>
        </div>

        <div class="org" :title="orgName()">
            <span class="av s" style="background:var(--grad)">{{ orgName().charAt(0) }}</span>
            <span class="tx" style="flex:1;min-width:0">
                <div class="t">{{ orgName() }}</div>
                <div class="s">{{ orgSub() }}</div>
            </span>
        </div>

        <nav class="nav" :aria-label="t('main_menu')">
            <template v-for="g in page.props.nav" :key="g.en">
                <div class="ng">{{ tt(g.en, g.ar) }}</div>
                <Link v-for="it in g.items" :key="it.id" :href="it.href" class="ni" :class="{ on: isOn(it) }"
                      :aria-label="tt(it.en, it.ar)" @click="drawer = false"
                      @mouseenter="showTip($event, tt(it.en, it.ar))" @mouseleave="hideTip" @focus="showTip($event, tt(it.en, it.ar))" @blur="hideTip">
                    <Icon :name="it.icon" />
                    <span class="lbl">{{ tt(it.en, it.ar) }}</span>
                    <span v-if="it.id === 'queue' && page.props.queue_waiting > 0" class="cnt hot">{{ page.props.queue_waiting }}</span>
                </Link>
            </template>
        </nav>

        <div class="foot">Vero Clinics · v0.1</div>

        <div v-if="tip" class="nav-tip" :style="{ top: tip.y + 'px', left: tip.x !== undefined ? tip.x + 'px' : 'auto', right: tip.r !== undefined ? tip.r + 'px' : 'auto' }">{{ tip.text }}</div>
    </aside>
</template>
