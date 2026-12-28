<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// "Export my data": the clinic's own records as CSV files in one zip. The medical records are asked for on purpose.
const props = defineProps({ groups: Array, company: String });
const { t } = useT();
const page = usePage();

const chosen = reactive(Object.fromEntries(props.groups.map((g) => [g.key, !g.sensitive && g.rows > 0])));
const confirm = reactive({ ok: false });
const picked = computed(() => props.groups.filter((g) => chosen[g.key]).map((g) => g.key));
const needsTick = computed(() => picked.value.includes('medical'));
const ready = computed(() => picked.value.length > 0 && (!needsTick.value || confirm.ok));
const url = computed(() => `/data-export/download?${picked.value.map((k) => `groups[]=${k}`).join('&')}${needsTick.value && confirm.ok ? '&confirm=1' : ''}`);
const err = computed(() => page.props.errors?.confirm);
</script>

<template>
    <Head :title="t('dx_title')" />
    <PageHeader :title="t('dx_title')" :subtitle="t('dx_sub')"><Link href="/settings" class="btn line"><Icon name="chevd" size="sm" />{{ t('dx_back') }}</Link></PageHeader>

    <Card :title="company" acc="blue" data-card="groups">
        <div class="col" style="gap:4px">
            <label v-for="g in groups" :key="g.key" class="row" data-group :data-key="g.key" style="gap:10px;padding:10px 6px;border-bottom:1px solid var(--line);align-items:flex-start">
                <input v-model="chosen[g.key]" type="checkbox" :name="'g_' + g.key" style="margin-top:4px">
                <span style="flex:1"><b>{{ t('dx_g_' + g.key) }}</b><div class="small mute">{{ t('dx_g_' + g.key + '_d') }}</div></span>
                <span class="small mute" dir="ltr" data-count>{{ g.rows }}</span>
            </label>
        </div>

        <div v-if="needsTick" class="note bad" style="margin-top:14px" data-medical><Icon name="alert" size="sm" />
            <span style="flex:1">{{ t('dx_medical_warning') }}<label class="row" style="gap:8px;margin-top:8px"><input v-model="confirm.ok" type="checkbox" name="confirm" data-confirm> {{ t('dx_confirm') }}</label></span></div>
        <div v-if="err" class="err" data-error>{{ err }}</div>

        <div class="row" style="gap:10px;margin-top:16px;align-items:center">
            <a v-if="ready" :href="url" class="btn" data-act="download"><Icon name="download" size="sm" />{{ t('dx_download') }}</a>
            <span v-else class="btn" style="opacity:.5;pointer-events:none" data-act="download-off"><Icon name="download" size="sm" />{{ t('dx_download') }}</span>
            <span class="hint">{{ t('dx_hint') }}</span>
        </div>
    </Card>
</template>
