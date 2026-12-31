<script setup>
import { computed, reactive } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ logs: Object, filters: Object, events: Array, people: Array, companies: Array, platform: Boolean, export: String });
const { t, nm } = useT();

const f = reactive({ ...props.filters });
const filtered = computed(() => Object.values(props.filters ?? {}).some(Boolean));
const base = props.platform ? '/platform/activity' : '/audit-log';
const apply = () => router.get(base, Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveScroll: true, preserveState: true, replace: true });
const clear = () => { Object.keys(f).forEach((k) => (f[k] = '')); apply(); };

// Known events are translated; anything else falls back to the plain line the server stored.
const evName = (e) => { const k = 'ev_' + e.replace('.', '_'); const s = t(k); return s === k ? e : s; };
const evTone = (e) => (/deactivated|suspended/.test(e) ? 'bad' : /created|invited|reactivated/.test(e) ? 'ok' : 'info');
</script>

<template>
    <Head :title="platform ? t('platform_activity') : t('audit_log')" />
    <PageHeader :title="platform ? t('platform_activity') : t('audit_log')" :subtitle="platform ? t('platform_activity_sub') : t('audit_log_sub')">
        <a :href="export" class="btn line"><Icon name="download" size="sm" />{{ t('export_csv') }}</a>
    </PageHeader>

    <div class="toolbar">
        <select v-model="f.event" class="inp" :aria-label="t('event')" @change="apply">
            <option value="">{{ t('all_events') }}</option>
            <option v-for="e in events" :key="e" :value="e">{{ evName(e) }}</option>
        </select>
        <select v-if="!platform" v-model="f.user" class="inp" :aria-label="t('user')" @change="apply">
            <option value="">{{ t('all_people') }}</option>
            <option v-for="p in people" :key="p.id" :value="String(p.id)">{{ p.name }}</option>
        </select>
        <select v-else v-model="f.company" class="inp" :aria-label="t('organization')" @change="apply">
            <option value="">{{ t('all_organizations') }}</option>
            <option v-for="c in companies" :key="c.id" :value="String(c.id)">{{ nm(c) }}</option>
        </select>
        <input v-model="f.from" class="inp" type="date" dir="ltr" :aria-label="t('from_date')" @change="apply">
        <input v-model="f.to" class="inp" type="date" dir="ltr" :aria-label="t('to_date')" @change="apply">
        <button class="btn ghost sm" type="button" @click="clear">{{ t('clear_filters') }}</button>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('when') }}</th><th>{{ t('event') }}</th><th>{{ t('details') }}</th><th>{{ t('user') }}</th>
                <th v-if="platform">{{ t('organization') }}</th><th>IP</th>
            </tr></thead>
            <tbody>
                <tr v-for="l in logs.data" :key="l.id">
                    <td dir="ltr" style="white-space:nowrap">{{ l.at }}</td>
                    <td><span class="bd nodot" :class="evTone(l.event)">{{ evName(l.event) }}</span></td>
                    <td>{{ l.description }}</td>
                    <td>{{ l.user ?? '—' }}</td>
                    <td v-if="platform">{{ l.company ? nm(l.company) : '—' }}</td>
                    <td dir="ltr" class="mute">{{ l.ip }}</td>
                </tr>
                <tr v-if="!logs.data.length"><td :colspan="platform ? 6 : 5" class="mute" style="text-align:center;padding:32px">{{ t(filtered ? 'no_activity_match' : 'no_activity') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="logs" />
    </div>
</template>
