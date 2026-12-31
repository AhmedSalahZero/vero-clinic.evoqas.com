<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';
import { ageShort } from '@/lib/age';

const props = defineProps({ patients: Object, filters: Object, counts: Object, tiles: Object, insurance_on: Boolean });
const { t, pn, nm } = useT();

const f = reactive({ q: props.filters.q, payer: props.filters.payer });
let timer;
const refresh = () => router.get('/patients', { q: f.q || undefined, payer: f.payer || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (k) => { f.payer = k === 'all' ? '' : k; refresh(); };

const chips = () => [['all', props.counts.all], ...(props.insurance_on ? [['cash', props.counts.cash], ['insurance', props.counts.insurance], ['corporate', props.counts.corporate]] : [])];
const on = (k) => (k === 'all' ? !f.payer : f.payer === k);
const badge = (p) => ({ cash: 'mute', insurance: 'info', corporate: 'vio' }[p] ?? 'mute');
const open = (p) => router.visit(`/patients/${p.id}`);
</script>

<template>
    <Head :title="t('pt_title')" />
    <PageHeader :title="t('pt_title')" :subtitle="t('pt_sub')">
        <Link href="/imports/patients" class="btn line" data-act="import"><Icon name="download" size="sm" />{{ t('im_import') }}</Link>
        <Link href="/patients/create" class="btn"><Icon name="plus" size="sm" />{{ t('pt_new') }}</Link>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('pt_tile_total')" :value="tiles.total" icon="users" color="blue" />
        <Tile :label="t('pt_tile_new')" :value="tiles.new" icon="plus" color="teal" />
        <Tile v-if="insurance_on" :label="t('pt_tile_insured')" :value="tiles.insured" icon="shield" color="violet" />
        <Tile v-if="tiles.allergy !== null" :label="t('pt_tile_allergy')" :value="tiles.allergy" icon="alert" color="amber" />
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('pt_search')" :aria-label="t('pt_search')" @input="typing"></div>
        <div v-if="insurance_on" class="chips">
            <button v-for="[k, n] in chips()" :key="k" type="button" class="chip" :class="{ on: on(k) }" @click="pick(k)">{{ t('pt_f_' + k) }} <span class="n">{{ n }}</span></button>
        </div>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('pt_col_patient') }}</th><th>{{ t('pt_col_agesex') }}</th><th>{{ t('phone') }}</th><th v-if="insurance_on">{{ t('pt_col_payer') }}</th><th>{{ t('pt_col_last') }}</th><th class="num">{{ t('pt_col_visits') }}</th>
            </tr></thead>
            <tbody>
                <tr v-for="p in patients.data" :key="p.id" class="rowlink" tabindex="0" @click="open(p)" @keydown.enter="open(p)">
                    <td><Person :name="pn(p)" :idx="p.id"><template #sub><span dir="ltr">{{ p.code }}</span><span v-if="p.elsewhere" class="bd mute nodot" style="margin-inline-start:6px" data-elsewhere>{{ nm(p.elsewhere) || t('pt_no_branch') }}</span></template></Person></td>
                    <td>{{ ageShort(t, p) || (p.age ?? '—') }} · {{ p.gender === 'M' ? t('pt_m') : t('pt_f') }}</td>
                    <td dir="ltr">{{ p.phone }}</td>
                    <td v-if="insurance_on">
                        <span class="bd" :class="badge(p.payer_type)">{{ t('pt_f_' + p.payer_type) }}</span>
                        <div v-if="p.insurer_name" class="xs mute">{{ nm(p, 'insurer_name') }}</div>
                    </td>
                    <td dir="ltr" class="mute">{{ p.last_visit ?? '—' }}</td>
                    <td class="num">{{ p.visits }}</td>
                </tr>
                <tr v-if="!patients.data.length"><td :colspan="insurance_on ? 6 : 5" class="mute" style="text-align:center;padding:32px">{{ t('pt_none_found') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="patients" />
    </div>
</template>
