<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Tile from '@/Components/Tile.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import Modal from '@/Components/Modal.vue';
import Pager from '@/Components/Pager.vue';
import PatientPicker from '@/Components/PatientPicker.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

const props = defineProps({ invoices: Object, filters: Object, counts: Object, tiles: Object, currency: String });
const { t, nm, pn } = useT();

const f = reactive({ q: props.filters.q, status: props.filters.status });
let timer;
const refresh = () => router.get('/invoices', { q: f.q || undefined, status: f.status || undefined }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pick = (k) => { f.status = k === 'all' ? '' : k; refresh(); };
const on = (k) => (k === 'all' ? !f.status : f.status === k);

const badge = (s) => ({ draft: 'mute', issued: 'ok', cancelled: 'bad' }[s] ?? 'mute');

// ── a new invoice: choose the patient, the services are added on the next page ──
const open = ref(false);
const patient = ref(null);
const busy = ref(false);
const create = () => busy.value || router.post('/invoices', { patient_id: patient.value.id }, { onStart: () => (busy.value = true), onFinish: () => (busy.value = false), onSuccess: () => (open.value = false) });
</script>

<template>
    <Head :title="t('inv_title')" />
    <PageHeader :title="t('inv_title')" :subtitle="t('inv_sub')">
        <button type="button" class="btn" @click="patient = null; open = true"><Icon name="plus" size="sm" />{{ t('inv_new') }}</button>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('inv_t_invoiced')" :value="`${money(tiles.invoiced)} ${currency}`" icon="receipt" color="blue" />
        <Tile :label="t('inv_t_drafts')" :value="tiles.drafts" icon="edit" color="amber" />
        <Tile :label="t('inv_t_patients')" :value="`${money(tiles.patients)} ${currency}`" icon="wallet" color="violet" />
        <Tile :label="t('inv_t_insurers')" :value="`${money(tiles.insurers)} ${currency}`" icon="shield" color="teal" />
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('inv_search')" :aria-label="t('inv_search')" @input="typing"></div>
        <div class="chips">
            <button v-for="k in ['all', 'draft', 'issued', 'unpaid', 'partial', 'paid', 'cancelled']" :key="k" type="button" class="chip" :class="{ on: on(k) }" @click="pick(k)">{{ t('inv_f_' + k) }} <span class="n">{{ counts[k] }}</span></button>
        </div>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('inv_col_no') }}</th><th>{{ t('inv_col_patient') }}</th><th class="num">{{ t('inv_col_total') }}</th>
                <th class="num">{{ t('inv_col_patient_share') }}</th><th class="num">{{ t('inv_col_insurer_share') }}</th><th class="num">{{ t('inv_col_paid') }}</th><th class="num">{{ t('inv_col_due') }}</th><th>{{ t('inv_col_status') }}</th>
            </tr></thead>
            <tbody>
                <tr v-for="i in invoices.data" :key="i.id" class="rowlink" @click="router.visit(`/invoices/${i.id}`)">
                    <td><Link :href="`/invoices/${i.id}`" class="b" dir="ltr" @click.stop>{{ i.number ?? t('inv_no_number') }}</Link><div class="xs mute" dir="ltr">{{ i.date }}</div></td>
                    <td><b>{{ pn(i.patient) }}</b><div class="xs mute"><span dir="ltr">{{ i.patient.code }}</span><template v-if="i.insurer"> · {{ nm(i.insurer) }}</template></div></td>
                    <td class="num" dir="ltr"><b>{{ money(i.total) }}</b> <span class="xs mute">{{ i.currency }}</span></td>
                    <td class="num" dir="ltr">{{ money(i.patient_share) }}</td>
                    <td class="num" dir="ltr">{{ i.insurer_share ? money(i.insurer_share) : '—' }}<div v-if="i.status === 'issued' && i.insurer_share" class="xs mute">{{ t('inv_ins_due') }} {{ money(i.insurer_due) }}</div></td>
                    <td class="num" dir="ltr">{{ i.status === 'issued' ? money(i.paid) : '—' }}</td>
                    <td class="num" dir="ltr"><b :class="{ neg: i.due > 0 }">{{ i.status === 'issued' ? money(i.due) : '—' }}</b></td>
                    <td><span class="bd" :class="badge(i.status)">{{ t('inv_status_' + i.status) }}</span>
                        <span v-if="i.pay_status" class="bd nodot" :class="{ unpaid: 'warn', partial: 'info', paid: 'ok', insurer: 'teal', free: 'mute' }[i.pay_status]" style="margin-inline-start:6px">{{ t('py_status_' + i.pay_status) }}</span>
                        <div v-if="i.patient_credit > 0" style="margin-top:4px"><span class="bd vio nodot" data-patient-credit>{{ t('inv_has_credit', { amount: money(i.patient_credit) }) }}</span></div></td>
                </tr>
                <tr v-if="!invoices.data.length"><td colspan="8" class="mute" style="text-align:center;padding:32px">{{ t('inv_none') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="invoices" />
    </div>

    <Modal v-if="open" @close="open = false">
        <form class="mdl" @submit.prevent="create" novalidate>
            <div class="mh"><h3>{{ t('inv_new') }}</h3><span class="sp"></span><button class="ib" type="button" :aria-label="t('close')" @click="open = false"><Icon name="x" /></button></div>
            <div class="mc"><p class="small mute" style="margin-bottom:12px">{{ t('inv_new_sub') }}</p><PatientPicker v-model="patient" search-url="/billing/patients" /><FieldError of="patient_id" /></div>
            <div class="mf"><button class="btn line" type="button" @click="open = false">{{ t('cancel') }}</button><button class="btn" type="submit" :disabled="!patient || busy">{{ t('save') }}</button></div>
        </form>
    </Modal>
</template>
