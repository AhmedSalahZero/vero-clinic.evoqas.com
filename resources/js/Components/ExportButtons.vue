<script setup>
import { nextTick, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// "Excel" and "PDF" on a list. Excel is the same list as a file (every row, not one page); PDF is the browser's print, which keeps Arabic right.
// `list` names the page's list that has a pager: all its rows are on the screen while it prints.
const props = defineProps({ list: { type: String, default: null } });
const MAX = 5000;                                                    // the same as App\Support\ListExport::LIMIT
const page = usePage();
const { t } = useT();
const busy = ref(false);
const href = () => { const u = page.url || '/'; return u + (u.includes('?') ? '&' : '?') + 'export=xlsx'; };
const print = () => {
    const rows = page.props[props.list];
    if (!(rows?.last_page > 1)) return window.print();
    if (rows.total > MAX) return router.replace({ preserveState: true, preserveScroll: true, props: (p) => ({ ...p, flash: { warning: t('print_too_long', { count: rows.total, max: MAX }) } }) });
    busy.value = true;
    router.reload({
        only: [props.list], data: { print: 1, page: 1 }, preserveUrl: true,
        onSuccess: async () => {
            await nextTick();
            window.addEventListener('afterprint', () => router.reload({ only: [props.list] }), { once: true });
            window.print();
        },
        onFinish: () => (busy.value = false),
    });
};
</script>

<template>
    <span class="no-print" style="display:inline-flex;gap:8px">
        <a :href="href()" class="btn line" data-test="export-excel"><Icon name="download" size="sm" />{{ t('export_excel') }}</a>
        <button type="button" class="btn line" :disabled="busy" data-test="export-pdf" @click="print"><Icon name="print" size="sm" />{{ t('export_pdf') }}</button>
    </span>
</template>
