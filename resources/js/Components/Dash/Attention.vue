<script setup>
import { Link } from '@inertiajs/vue3';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// "Needs attention": what is waiting for someone, with a number and where to go.
defineProps({ items: { type: Array, default: () => [] } });
const { t } = useT();
</script>

<template>
    <Card :title="t('db_c_attention')" acc="amber" data-card="attention">
        <div v-if="!items.length" class="mute small" data-none><Icon name="check" size="sm" /> {{ t('db_att_none') }}</div>
        <div v-else class="col" style="gap:4px">
            <Link v-for="i in items" :key="i.key" :href="i.href" class="row" data-attention :data-key="i.key" style="padding:9px 8px;border-radius:10px;gap:10px">
                <span class="bd nodot" :class="i.severity === 'bad' ? 'bad' : 'warn'" data-count>{{ i.count }}</span>
                <span style="flex:1">{{ t('db_att_' + i.key) }}<span v-if="i.amount !== null" class="mute small"> · <span dir="ltr">{{ money(i.amount) }}</span></span></span>
                <Icon name="chevd" size="sm" />
            </Link>
        </div>
    </Card>
</template>
