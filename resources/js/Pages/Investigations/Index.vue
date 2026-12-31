<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import Tile from '@/Components/Tile.vue';
import Person from '@/Components/Person.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';

// The worklist of the laboratory (kind = lab) and of radiology (kind = rad): the same screen, two menu entries.
const props = defineProps({ kind: String, rows: Object, filters: Object, steps: Array, counts: Object, tiles: Object, tests: Array, can_write: Boolean, can_start: { type: Boolean, default: true }, can_edit_tests: Boolean, base: String });
const { t, nm, pn } = useT();

const isLab = props.kind === 'lab';
const BADGE = { requested: 'warn', sample: 'info', scanned: 'info', released: 'ok', reported: 'ok' };

const f = reactive({ q: props.filters.q, status: props.filters.status });
let timer;
const refresh = () => router.get(props.base, { q: f.q || undefined, status: f.status || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (k) => { f.status = k === 'all' ? '' : k; refresh(); };
const on = (k) => (k === 'all' ? !f.status : f.status === k);

// a request for someone who walked in
const adding = ref(false);
const patient = ref(null);
const testId = ref('');
const create = () => {
    if (!patient.value || !testId.value) return;
    router.post(props.base, { patient_id: patient.value.id, service_id: Number(testId.value) });
};

const actionLabel = (r) => (r.status === props.steps[0] ? t(isLab ? 'lx_act_sample' : 'lx_act_scan') : r.status === props.steps[1] ? t(isLab ? 'lx_act_enter' : 'lx_act_report') : t('lx_act_view'));
const turnaround = () => (props.tiles.turnaround_hours === null ? '—' : t('lx_hours', { n: props.tiles.turnaround_hours }));
</script>

<template>
    <Head :title="t(isLab ? 'lx_lab_title' : 'lx_rad_title')" />
    <PageHeader :title="t(isLab ? 'lx_lab_title' : 'lx_rad_title')" :subtitle="t(isLab ? 'lx_lab_sub' : 'lx_rad_sub')">
        <Link v-if="can_edit_tests" href="/lab/tests" class="btn line"><Icon name="sliders" size="sm" />{{ t('lx_manage_tests') }}</Link>
        <button v-if="can_start" type="button" class="btn" data-act="new-request" @click="adding = !adding"><Icon name="plus" size="sm" />{{ t('lx_new') }}</button>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('lx_t_today')" :value="tiles.today" :icon="isLab ? 'flask' : 'scan'" color="blue" />
        <Tile :label="t(isLab ? 'lx_t_waiting_lab' : 'lx_t_waiting_rad')" :value="tiles.waiting" icon="clock" color="amber" />
        <Tile :label="t(isLab ? 'lx_t_working_lab' : 'lx_t_working_rad')" :value="tiles.working" icon="edit" color="teal" />
        <Tile :label="t('lx_t_turn')" :value="turnaround()" icon="activity" color="green" />
    </div>

    <section v-if="adding && can_start" class="card" style="--acc:var(--blue);margin-bottom:16px" data-panel="new-request">
        <div class="ch"><h3>{{ t('lx_new_title') }}</h3></div>
        <div class="form">
            <div class="fld" style="grid-column:1/-1"><label>{{ t('lx_col_patient') }}</label><PatientPicker v-model="patient" :search-url="`${base}/patients`" /><FieldError of="patient_id" /></div>
            <div class="fld"><label>{{ t(isLab ? 'lx_pick_test' : 'lx_pick_scan') }}</label>
                <select v-model="testId" class="inp" name="service_id"><option value="">{{ t('lx_pick_supplier') }}</option><option v-for="s in tests" :key="s.id" :value="s.id">{{ nm(s) }}</option></select><FieldError of="service_id" /></div>
        </div>
        <div class="hint" style="margin:10px 0">{{ t('lx_new_hint') }}</div>
        <button type="button" class="btn" :disabled="!patient || !testId" data-act="create-request" @click="create"><Icon name="plus" size="sm" />{{ t('lx_create') }}</button>
    </section>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('lx_search')" :aria-label="t('lx_search')" @input="typing"></div>
        <div class="chips">
            <button type="button" class="chip" :class="{ on: on('all') }" @click="pick('all')">{{ t('lx_f_all') }} <span class="n">{{ counts.all }}</span></button>
            <button v-for="s in steps" :key="s" type="button" class="chip" :class="{ on: on(s) }" @click="pick(s)">{{ t('lx_st_' + s) }} <span class="n">{{ counts[s] }}</span></button>
            <button v-if="isLab" type="button" class="chip" :class="{ on: on('abnormal') }" @click="pick('abnormal')">{{ t('lx_f_abnormal') }} <span class="n">{{ counts.abnormal }}</span></button>
        </div>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('lx_col_request') }}</th><th>{{ t('lx_col_patient') }}</th><th>{{ t(isLab ? 'lx_col_test' : 'lx_col_scan') }}</th>
                <th>{{ t('lx_col_by') }}</th><th>{{ t('lx_col_status') }}</th><th></th>
            </tr></thead>
            <tbody>
                <tr v-for="r in rows.data" :key="r.id">
                    <td><span class="b" dir="ltr">{{ r.number }}</span><div class="xs mute" dir="ltr">{{ r.requested_date }} {{ r.requested }}</div></td>
                    <td><Person :name="pn(r.patient)" :idx="r.patient.id"><template #sub><span dir="ltr">{{ r.patient.code }}</span></template></Person></td>
                    <td>{{ nm(r) }}
                        <div class="xs"><span v-if="r.external" class="bd vio nodot">{{ t('lx_outside') }}</span> <span v-if="!r.from_visit" class="bd mute nodot">{{ t('lx_walkin') }}</span></div></td>
                    <td>{{ r.ordered_by || '—' }}</td>
                    <td><span class="bd" :class="BADGE[r.status]">{{ t('lx_st_' + r.status) }}</span>
                        <span v-if="r.has_abnormal" class="bd bad nodot" style="margin-inline-start:4px">{{ t('lx_abnormal_tag') }}</span></td>
                    <td class="num"><Link :href="`/investigations/${r.id}`" class="btn sm" :class="r.status === steps[2] ? 'line' : 'soft'">{{ actionLabel(r) }}</Link></td>
                </tr>
                <tr v-if="!rows.data.length"><td colspan="6" class="mute" style="text-align:center;padding:32px">{{ t('lx_none') }}<div class="small">{{ t('lx_none_hint') }}</div></td></tr>
            </tbody>
        </table>
        <Pager :data="rows" />
    </div>
</template>
