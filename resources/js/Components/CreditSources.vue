<script setup>
import { Link } from '@inertiajs/vue3';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// How the credit a patient has came to be, newest first: what came in, and what was used or given back (below zero).
// The reference says which bill the money was paid for, or which invoice used it. An advance leads to its receipt, where it can be voided.
defineProps({ sources: { type: Object, default: () => ({ rows: [], older: 0 }) } });
const { t, nm } = useT();
</script>

<template>
    <div v-if="sources.rows.length" data-credit-sources style="margin-top:10px">
        <div class="xs mute">{{ t('pc_sources') }}</div>
        <div v-for="s in sources.rows" :key="s.kind + s.number" class="row small" style="gap:4px 8px;flex-wrap:wrap;padding:4px 0">
            <span class="mute" dir="ltr">{{ s.date }}</span>
            <span><Link v-if="s.id" :href="`/payments/${s.id}`" class="b">{{ t('pc_src_' + s.kind) }}</Link><template v-else>{{ t('pc_src_' + s.kind) }}</template><template v-if="s.branch"> · {{ nm(s.branch) }}</template><template v-if="s.reference"> · <bdi>{{ s.reference }}</bdi></template></span>
            <b dir="ltr" style="margin-inline-start:auto">{{ money(s.amount) }}</b>
        </div>
        <div v-if="sources.older" class="xs mute">{{ t('pc_older', { n: sources.older }) }}</div>
    </div>
</template>
