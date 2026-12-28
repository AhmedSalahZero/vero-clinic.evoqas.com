<script setup>
import { usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// "Excel" and "PDF" on a list. Excel is the same list as a file (every row, not one page); PDF is the browser's print, which keeps Arabic right.
const page = usePage();
const { t } = useT();
const href = () => { const u = page.url || '/'; return u + (u.includes('?') ? '&' : '?') + 'export=xlsx'; };
const print = () => window.print();
</script>

<template>
    <span class="no-print" style="display:inline-flex;gap:8px">
        <a :href="href()" class="btn line" data-test="export-excel"><Icon name="download" size="sm" />{{ t('export_excel') }}</a>
        <button type="button" class="btn line" data-test="export-pdf" @click="print"><Icon name="print" size="sm" />{{ t('export_pdf') }}</button>
    </span>
</template>
