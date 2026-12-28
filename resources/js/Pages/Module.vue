<script setup>
import { Head, Link } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ module: Object, phase: Number });
const { t, tt } = useT();
</script>

<template>
    <Head :title="tt(module.en, module.ar)" />
    <PageHeader :title="tt(module.en, module.ar)" />

    <Card acc="amber">
        <div style="padding:48px 16px;text-align:center">
            <div class="av l" style="margin:0 auto 16px;background:var(--grad)"><Icon :name="module.icon" size="lg" /></div>
            <h3 style="font-size:18px;font-weight:700">{{ t('module_coming') }}</h3>
            <p class="mute" style="margin:8px auto 18px;max-width:460px">{{ t('module_phase', { phase: phase }) }}</p>
            <Link href="/dashboard" class="btn line">{{ t('back_to_dashboard') }}</Link>
        </div>
    </Card>
</template>
