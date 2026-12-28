<script setup>
import { Link } from '@inertiajs/vue3';
import { useT } from '@/composables/useT';

// The tabs of the "For the auditor" area. Only the tabs the person may open are given.
defineProps({ tabs: { type: Array, required: true }, active: { type: String, required: true } });
const { t } = useT();
const HREF = { journal: '/auditor/journal', ledger: '/auditor/ledger', coa: '/auditor/chart', trial: '/auditor/trial', bookscheck: '/auditor/checks', closing: '/auditor/closing' };
</script>

<template>
    <nav class="chips" style="margin-bottom:16px" :aria-label="t('au_title')">
        <Link v-for="id in tabs" :key="id" :href="HREF[id]" class="chip" :class="{ on: id === active }" :data-test="'au-tab-' + id">{{ t('au_tab_' + id) }}</Link>
    </nav>
</template>
