<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import { useT } from '@/composables/useT';
import { addMonths, money, parseDate, toDateString } from '@/lib/format';

defineProps({ rows: Array, tiles: Object, warn_days: Number });
const { t, nm } = useT();


const open = ref(false);
const current = ref(null);
const form = useForm({ max_users: 1, price_per_user: 0, subscription_ends_at: '' });

const edit = (r) => {
    current.value = r; form.clearErrors();
    Object.assign(form, { max_users: r.max_users ?? r.users, price_per_user: r.price_per_user, subscription_ends_at: r.ends_at ?? '' });
    open.value = true;
};
const save = () => form.patch(`/platform/subscriptions/${current.value.id}`, { preserveScroll: true, onSuccess: () => (open.value = false) });

// Shortcut: push the end date forward from today, or from the current end date when it is still in the future.
const plusMonths = (n) => {
    const base = current.value?.ends_at && !current.value.lapsed ? parseDate(current.value.ends_at) : new Date();
    form.subscription_ends_at = toDateString(addMonths(base, n));
};

const state = (r) => (!r.is_active ? ['bad', 'sub_suspended'] : r.lapsed ? ['bad', 'sub_lapsed'] : r.expiring ? ['warn', 'sub_expiring'] : ['ok', 'sub_active']);
</script>

<template>
    <Head :title="t('subscriptions')" />
    <PageHeader :title="t('subscriptions')" :subtitle="t('subscriptions_sub')" />

    <div class="tiles">
        <Tile :label="t('organizations')" :value="tiles.orgs" icon="building" color="blue" />
        <Tile :label="t('active_subscriptions')" :value="tiles.active" icon="check" color="green" />
        <Tile :label="t('sub_expiring')" :value="tiles.expiring" icon="clock" color="amber" :note="t('within_days', { n: warn_days })" />
        <Tile :label="t('expired')" :value="tiles.lapsed" icon="alert" color="red" />
        <Tile :label="t('monthly_recurring')" :value="money(tiles.mrr)" icon="wallet" color="teal" />
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('organization') }}</th>
                <th class="num">{{ t('users') }}</th>
                <th class="num">{{ t('price_per_user') }}</th>
                <th class="num">{{ t('monthly_total') }}</th>
                <th>{{ t('subscription_ends') }}</th>
                <th>{{ t('status') }}</th>
                <th></th>
            </tr></thead>
            <tbody>
                <tr v-for="r in rows" :key="r.id">
                    <td><b>{{ nm(r) }}</b></td>
                    <td class="num" dir="ltr" :class="{ neg: r.max_users !== null && r.users > r.max_users }">{{ r.users }} / {{ r.max_users ?? '∞' }}</td>
                    <td class="num" dir="ltr">{{ money(r.price_per_user) }} <span class="xs mute">{{ r.currency }}</span></td>
                    <td class="num" dir="ltr"><b>{{ money(r.monthly_total) }}</b> <span class="xs mute">{{ r.currency }}</span></td>
                    <td dir="ltr" style="white-space:nowrap">
                        <template v-if="r.ends_at">
                            {{ r.ends_at }}
                            <div class="xs" :class="r.lapsed ? 'dn' : 'mute'">{{ r.lapsed ? t('sub_lapsed') : t('days_left', { n: r.days_left }) }}</div>
                        </template>
                        <span v-else class="mute">{{ t('never_ends') }}</span>
                    </td>
                    <td><span class="bd" :class="state(r)[0]">{{ t(state(r)[1]) }}</span></td>
                    <td class="num"><button class="btn line sm" type="button" @click="edit(r)">{{ t('renew_subscription') }}</button></td>
                </tr>
                <tr v-if="!rows.length"><td colspan="7" class="mute" style="text-align:center;padding:32px">{{ t('no_organizations') }}</td></tr>
            </tbody>
        </table>
    </div>

    <Modal v-if="open" @close="open = false">
        <form class="mdl" @submit.prevent="save" novalidate>
            <div class="mh"><h3>{{ t('renew_subscription_for') }} — {{ nm(current) }}</h3><span class="sp"></span>
                <button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc">
                <p class="small mute" style="margin-bottom:14px">{{ t('renew_hint') }}</p>
                <div class="form">
                    <div class="fld"><label>{{ t('users_bought') }}</label>
                        <input v-model="form.max_users" class="inp" type="number" min="1" step="1" dir="ltr">
                        <div v-if="form.errors.max_users" class="err">{{ form.errors.max_users }}</div></div>
                    <div class="fld"><label>{{ t('price_per_user_month') }} ({{ current.currency }})</label>
                        <input v-model="form.price_per_user" class="inp" type="number" min="0" step="0.01" dir="ltr">
                        <div v-if="form.errors.price_per_user" class="err">{{ form.errors.price_per_user }}</div></div>
                    <div class="fld full"><label>{{ t('subscription_end_date') }}</label>
                        <input v-model="form.subscription_ends_at" class="inp" type="date" dir="ltr">
                        <div v-if="form.errors.subscription_ends_at" class="err">{{ form.errors.subscription_ends_at }}</div>
                        <div class="chips" style="margin-top:4px">
                            <button v-for="n in [1, 3, 6, 12]" :key="n" class="chip" type="button" @click="plusMonths(n)">{{ t('plus_months', { n }) }}</button>
                        </div></div>
                </div>

                <div class="b" style="margin:20px 0 8px">{{ t('subscription_history') }}</div>
                <div v-if="current.history.length" class="tl">
                    <div v-for="(h, i) in current.history" :key="i" class="ev" style="--c:var(--blue)">
                        <div class="d" dir="ltr" style="text-align:start">{{ h.on }}</div>
                        <div class="t">{{ t('kind_' + h.kind) }} · <span dir="ltr">{{ h.ends_at }}</span></div>
                        <div class="xs mute" dir="ltr" style="text-align:start">{{ h.max_users }} × {{ money(h.price_per_user) }}<span v-if="h.by"> · {{ h.by }}</span></div>
                    </div>
                </div>
                <div v-else class="small mute">{{ t('no_history') }}</div>
            </div>
            <div class="mf">
                <button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button>
                <button class="btn" type="submit" :disabled="form.processing">{{ t('save') }}</button>
            </div>
        </form>
    </Modal>
</template>
