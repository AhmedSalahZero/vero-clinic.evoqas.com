<script setup>
import { ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';
import { money, percentOf } from '@/lib/format';

const props = defineProps({ companies: Object, warn_days: Number });
const { t, nm } = useT();

const pct = (c) => percentOf(c.users_count, c.max_users);

// ── delete: permanent, so the Super Admin must type the organization's name ──
const doomed = ref(null);
const del = useForm({ confirm_name: '' });
const askDelete = (c) => { doomed.value = c; del.reset(); del.clearErrors(); };
const confirmDelete = () => del.delete(`/platform/organizations/${doomed.value.id}`, { preserveScroll: true, onSuccess: () => (doomed.value = null) });
const nameMatches = () => doomed.value && del.confirm_name.trim() === doomed.value.name.trim();

const enter = (c) => router.post(`/platform/organizations/${c.id}/enter`);
const toggle = (c) => router.patch(`/platform/organizations/${c.id}/toggle-active`, { on: !c.is_active }, { preserveScroll: true });
const state = (c) => (!c.is_active ? ['bad', 'sub_suspended'] : c.lapsed ? ['bad', 'sub_lapsed'] : c.days_left !== null && c.days_left <= props.warn_days ? ['warn', 'sub_expiring'] : ['ok', 'sub_active']);
</script>

<template>
    <Head :title="t('organizations')" />
    <PageHeader :title="t('organizations')" :subtitle="t('organizations_sub')">
        <Link href="/platform/organizations/create" class="btn"><Icon name="plus" size="sm" />{{ t('new_organization') }}</Link>
    </PageHeader>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('organization') }}</th>
                <th>{{ t('users') }}</th>
                <th class="num">{{ t('price_per_user') }}</th>
                <th class="num">{{ t('monthly_total') }}</th>
                <th>{{ t('subscription_ends') }}</th>
                <th>{{ t('status') }}</th>
                <th></th>
            </tr></thead>
            <tbody>
                <tr v-for="c in companies.data" :key="c.id">
                    <td style="min-width:190px"><b>{{ nm(c) }}</b>
                        <div class="xs mute">{{ t('type_' + c.clinic_type) }}</div></td>
                    <td dir="ltr" style="min-width:120px">
                        <b>{{ c.users_count }}</b><span class="mute"> / {{ c.max_users ?? '∞' }}</span>
                        <div v-if="c.max_users" class="pbar org-use"><i :style="{ width: pct(c) + '%' }" :class="{ hot: pct(c) >= 90 }"></i></div>
                    </td>
                    <td class="num" dir="ltr">{{ money(c.price_per_user) }} <span class="xs mute">{{ c.currency }}</span></td>
                    <td class="num" dir="ltr"><b>{{ money(c.monthly_total) }}</b> <span class="xs mute">{{ c.currency }}</span></td>
                    <td dir="ltr" style="white-space:nowrap">
                        <template v-if="c.ends_at">
                            {{ c.ends_at }}
                            <div class="xs" :class="c.lapsed ? 'dn' : 'mute'">{{ c.lapsed ? t('sub_lapsed') : t('days_left', { n: c.days_left }) }}</div>
                        </template>
                        <span v-else class="mute">{{ t('never_ends') }}</span>
                    </td>
                    <td>
                        <span class="bd" :class="state(c)[0]">{{ t(state(c)[1]) }}</span>
                        <span v-if="!c.setup_done" class="bd warn nodot">{{ t('setup_pending') }}</span>
                    </td>
                    <td class="num">
                        <div class="row" style="gap:6px;justify-content:flex-end">
                            <button class="btn sm" type="button" :title="t('enter_org_hint')" @click="enter(c)"><Icon name="lock" size="sm" />{{ t('enter_org') }}</button>
                            <Link :href="`/platform/organizations/${c.id}/edit`" class="btn line sm">{{ t('edit') }}</Link>
                            <button class="btn line sm" type="button" @click="toggle(c)">{{ c.is_active ? t('suspend') : t('reactivate') }}</button>
                            <button class="btn line sm dangerbtn" type="button" @click="askDelete(c)"><Icon name="x" size="sm" />{{ t('delete_org') }}</button>
                        </div>
                    </td>
                </tr>
                <tr v-if="!companies.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('no_organizations') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="companies" />
    </div>

    <Modal v-if="doomed" @close="doomed = null">
        <form class="mdl" @submit.prevent="confirmDelete" novalidate>
            <div class="mh"><h3>{{ t('delete_org_title') }} — {{ nm(doomed) }}</h3><span class="sp"></span>
                <button class="ib" type="button" :aria-label="t('close')" @click="doomed = null"><Icon name="x" /></button></div>
            <div class="mc">
                <div class="delbox" role="alert">
                    <b>{{ t('delete_org_warning') }}</b>
                    <div style="margin-top:8px">{{ t('delete_removes') }}</div>
                    <ul>
                        <li>{{ t('delete_count_users', { n: doomed.delete_info.users }) }}</li>
                        <li>{{ t('delete_count_branches', { n: doomed.delete_info.branches }) }}</li>
                        <li>{{ t('delete_count_entries', { n: doomed.delete_info.entries }) }}</li>
                    </ul>
                    <div style="margin-top:6px">{{ t('delete_also') }}</div>
                </div>
                <p class="small mute" style="margin-bottom:12px">{{ t('delete_instead') }}</p>
                <div class="fld"><label>{{ t('delete_type_name') }} <b dir="auto">{{ doomed.name }}</b></label>
                    <input v-model="del.confirm_name" class="inp" autocomplete="off" dir="auto">
                    <div v-if="del.errors.confirm_name" class="err">{{ del.errors.confirm_name }}</div></div>
            </div>
            <div class="mf">
                <button class="btn line" type="button" @click="doomed = null">{{ t('cancel') }}</button>
                <button class="btn red" type="submit" :disabled="del.processing || !nameMatches()">{{ t('delete_forever') }}</button>
            </div>
        </form>
    </Modal>
</template>
