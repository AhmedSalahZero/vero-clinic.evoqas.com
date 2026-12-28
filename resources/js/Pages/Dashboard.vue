<script setup>
import { computed } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Owner from '@/Pages/Dashboards/Owner.vue';
import Branch from '@/Pages/Dashboards/Branch.vue';
import Doctor from '@/Pages/Dashboards/Doctor.vue';
import Front from '@/Pages/Dashboards/Front.vue';
import Accountant from '@/Pages/Dashboards/Accountant.vue';
import Simple from '@/Pages/Dashboards/Simple.vue';
import { useT } from '@/composables/useT';
import { moneyAbs as money } from '@/lib/format';

const props = defineProps({ platform: Object, alerts: { type: Array, default: () => [] }, dash: { type: Object, default: null } });
const page = usePage();
const { t, tt, isAr } = useT();

const user = computed(() => page.props.auth.user);
// First name without a title: "Dr. Karim Nassar" → "Karim"
const firstName = computed(() => user.value.name.replace(/^(dr|eng|prof|mr|mrs|ms)\.?\s+/i, '').replace(/^د\.?\s*/, '').split(/\s+/)[0]);
const greeting = computed(() => {
    const h = new Date().getHours();
    return h < 12 ? t('good_morning') : h < 18 ? t('good_afternoon') : t('good_evening');
});

// What this person can open today (menu items minus the dashboard itself)
const shortcuts = computed(() => page.props.nav.flatMap((g) => g.items).filter((i) => i.id !== 'home').slice(0, 8));
const ack = (a) => router.post(`/alerts/${a.id}/acknowledge`, {}, { preserveScroll: true });
// which dashboard fits the person's role
const PAGES = { owner: Owner, branch: Branch, doctor: Doctor, front: Front, accountant: Accountant };
const page_ = computed(() => (props.dash ? PAGES[props.dash.kind] || Simple : null));
const features = computed(() => Object.entries(user.value.company?.features ?? {}));
</script>

<template>
    <Head :title="t('dashboard')" />
    <PageHeader :title="`${greeting}${isAr() ? '، ' : ', '}${firstName}`" :subtitle="`${tt(user.role_en, user.role_ar)}${user.company ? ' · ' + tt(user.company.name, user.company.name_ar) : ''}`" />

    <div v-if="user.role === 'owner' && user.company && !user.company.setup_done" class="note info" role="status">
        <Icon name="sliders" size="sm" />
        <span style="flex:1">{{ t('setup_banner') }}</span>
        <Link href="/setup" class="btn sm">{{ t('start_setup') }}</Link>
    </div>

    <Card v-if="alerts.length" :title="t('al_title')" acc="red" style="margin-bottom:16px">
        <div v-for="a in alerts" :key="a.id" class="note" :class="a.severity === 'danger' ? 'bad' : ''" role="alert" style="margin:0 0 8px">
            <Icon name="alert" size="sm" />
            <span style="flex:1"><b>{{ t('al_cash_variance', { number: a.data.number }) }}</b> —
                {{ a.data.variance < 0 ? t('al_short', { n: money(a.data.variance) }) : t('al_over', { n: money(a.data.variance) }) }}
                <span class="mute small"> · {{ t('al_cashier', { name: a.data.cashier }) }} · <span dir="ltr">{{ a.at }}</span></span></span>
            <button type="button" class="btn line sm" @click="ack(a)">{{ t('al_ack') }}</button>
        </div>
    </Card>

    <div v-if="platform" class="tiles">
        <Tile :label="t('organizations')" :value="platform.organizations" icon="building" color="blue" />
        <Tile :label="t('active_orgs')" :value="platform.active" icon="check" color="green" />
        <Tile :label="t('branches_title')" :value="platform.branches" icon="layers" color="teal" />
        <Tile :label="t('users')" :value="platform.users" icon="users" color="violet" />
    </div>

    <div v-if="dash" data-dashboard :data-kind="dash.kind"><component :is="page_" :d="dash" /></div>

    <div v-else class="grid g-21">
        <Card :title="t('your_workspace')" acc="blue">
            <p class="mute" style="margin-bottom:14px">{{ t('foundation_note') }}</p>
            <div class="grid" style="gap:10px;grid-template-columns:repeat(auto-fill,minmax(190px,1fr))">
                <Link v-for="s in shortcuts" :key="s.id" :href="s.href" class="btn line" style="justify-content:flex-start;height:46px">
                    <Icon :name="s.icon" size="sm" /> {{ tt(s.en, s.ar) }}
                </Link>
            </div>
        </Card>

        <Card v-if="user.company" :title="t('clinic_modules')" acc="teal">
            <div class="col" style="gap:8px">
                <div v-for="[k, on] in features" :key="k" class="row small">
                    <Icon :name="on ? 'check' : 'x'" size="sm" :style="{ color: on ? 'var(--green)' : 'var(--faint)' }" />
                    <span :class="{ faint: !on }">{{ t('feat_' + k) }}</span>
                </div>
            </div>
        </Card>
    </div>
</template>
