<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';

import { percentOf } from '@/lib/format';
const props = defineProps({ users: Object, filters: Object, roles: Array, branch_list: Array, limit: Object });
const { t, nm, label } = useT();

// ── filters (the list is refreshed from the server) ──
const f = reactive({ q: props.filters.q, role: props.filters.role, status: props.filters.status });
let timer;
const refresh = () => router.get('/users', { q: f.q || undefined, role: f.role || undefined, status: f.status || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };

const roleName = (v) => { const r = props.roles.find((x) => x.value === v); return r ? label(r) : v; };
const branchName = (id) => { const b = props.branch_list.find((x) => x.id === id); return b ? nm(b) : t('all_branches'); };
const full = () => props.limit.max !== null && props.limit.used >= props.limit.max;
const pct = () => percentOf(props.limit.used, props.limit.max);

const toggle = (u) => router.patch(`/users/${u.id}/toggle-active`, { on: !u.is_active }, { preserveScroll: true });
const resend = (u) => router.post(`/users/${u.id}/resend-invitation`, {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('users')" />
    <PageHeader :title="t('users')" :subtitle="t('users_sub')">
        <Link v-if="!full()" href="/users/create" class="btn"><Icon name="plus" size="sm" />{{ t('add_user') }}</Link>
        <button v-else class="btn" type="button" disabled><Icon name="plus" size="sm" />{{ t('add_user') }}</button>
    </PageHeader>

    <div v-if="limit.max !== null" class="note" :class="full() ? '' : 'info'" role="status">
        <Icon name="info" size="sm" />
        <div style="flex:1">
            <div><b>{{ t('users_in_use', { used: limit.used, max: limit.max }) }}</b></div>
            <div v-if="full()">{{ t('limit_reached_note') }}</div>
            <div class="pbar org-use wide"><i :style="{ width: pct() + '%' }" :class="{ hot: full() }"></i></div>
        </div>
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('search_people')" :aria-label="t('search_people')" @input="typing"></div>
        <select v-model="f.role" class="inp" :aria-label="t('role')" @change="refresh">
            <option value="">{{ t('all_roles') }}</option>
            <option v-for="r in roles" :key="r.value" :value="r.value">{{ label(r) }}</option>
        </select>
        <select v-model="f.status" class="inp" :aria-label="t('status')" @change="refresh">
            <option value="">{{ t('all_statuses') }}</option>
            <option value="active">{{ t('active') }}</option>
            <option value="inactive">{{ t('inactive') }}</option>
        </select>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('full_name') }}</th><th>{{ t('role') }}</th><th>{{ t('access') }}</th><th>{{ t('branch_col') }}</th><th>{{ t('last_sign_in') }}</th><th>{{ t('status') }}</th><th></th>
            </tr></thead>
            <tbody>
                <tr v-for="u in users.data" :key="u.id">
                    <td><b>{{ u.name }}</b> <span v-if="u.is_me" class="bd info nodot">{{ t('you') }}</span>
                        <div class="xs mute" dir="ltr">{{ u.email }}</div></td>
                    <td>{{ roleName(u.role) }} <span v-if="u.sees_patients" class="bd info nodot">{{ t('us_sees_badge') }}</span></td>
                    <td><span v-if="u.screens === null" class="bd teal nodot">{{ t('full_access') }}</span><span v-else class="mute">{{ t('screens_count', { n: u.screens }) }}</span></td>
                    <td>{{ branchName(u.branch_id) }}</td>
                    <td class="mute">{{ u.last_login_at ?? '—' }}</td>
                    <td>
                        <span v-if="!u.is_active" class="bd bad">{{ t('inactive') }}</span>
                        <span v-else-if="u.pending" class="bd warn">{{ t('invited') }}</span>
                        <span v-else class="bd ok">{{ t('active') }}</span>
                    </td>
                    <td class="num" style="white-space:nowrap">
                        <Link :href="`/users/${u.id}/edit`" class="btn line sm">{{ t('edit') }}</Link>
                        <button v-if="u.pending && u.is_active" class="btn line sm" type="button" @click="resend(u)">{{ t('resend_invitation') }}</button>
                        <button v-if="!u.is_me" class="btn line sm" type="button" @click="toggle(u)">{{ u.is_active ? t('deactivate') : t('reactivate') }}</button>
                    </td>
                </tr>
                <tr v-if="!users.data.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('no_users_found') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="users" />
    </div>
</template>
