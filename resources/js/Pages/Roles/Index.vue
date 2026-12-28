<script setup>
import { Head } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

const props = defineProps({ roles: Array, groups: Array, counts: Object });
const { t, label } = useT();
</script>

<template>
    <Head :title="t('roles_permissions')" />
    <PageHeader :title="t('roles_permissions')" :subtitle="t('roles_sub')" />

    <div class="note info"><Icon name="info" size="sm" /><span>{{ t('roles_note') }}</span></div>

    <Card pad0>
        <div class="tw" style="max-height:none">
            <table class="tbl perm">
                <thead><tr>
                    <th>{{ t('screen') }}</th>
                    <th v-for="r in roles" :key="r.value" class="c" style="white-space:normal;min-width:84px">
                        {{ label(r) }}<div class="xs mute">{{ counts[r.value] ?? 0 }} {{ t('people') }}</div>
                    </th>
                </tr></thead>
                <tbody v-for="g in groups" :key="g.en">
                    <tr><td :colspan="roles.length + 1" class="b" style="background:var(--s2)">{{ label(g) }}</td></tr>
                    <tr v-for="i in g.items" :key="i.id" :class="{ mute: i.off }">
                        <td>{{ label(i) }} <span v-if="i.off" class="bd mute nodot">{{ t('module_off') }}</span></td>
                        <td v-for="r in roles" :key="r.value" class="c">
                            <Icon v-if="i.roles.includes(r.value)" name="check" size="sm" :style="{ color: i.off ? 'var(--faint)' : 'var(--green)' }" :aria-label="t('allowed')" />
                            <span v-else class="faint" aria-hidden="true">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Card>
</template>
