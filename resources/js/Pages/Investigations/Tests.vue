<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import FieldError from '@/Components/FieldError.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';

// The clinic's own list of lab tests: what each one reports, with its unit and normal range. Nothing is pre-loaded.
const props = defineProps({ tests: Array });
const { t, nm } = useT();

const open = reactive({});
const draft = reactive(Object.fromEntries(props.tests.map((s) => [s.id, s.fields.map((f) => ({ ...f, ref_low: f.ref_low ?? '', ref_high: f.ref_high ?? '', unit: f.unit ?? '', name_ar: f.name_ar ?? '' }))])));

const add = (id) => draft[id].push({ name: '', name_ar: '', unit: '', ref_low: '', ref_high: '' });
const drop = (id, i) => draft[id].splice(i, 1);
const blank = (f) => ['name', 'name_ar', 'unit', 'ref_low', 'ref_high'].every((k) => String(f[k] ?? '').trim() === '');
const sent = ref(null);                                              // the test saved last: a refusal is about this one
const save = (s) => { sent.value = s.id; draft[s.id] = draft[s.id].filter((f) => !blank(f)); router.put(`/lab/tests/${s.id}`, {
    fields: draft[s.id].map((f) => ({ name: f.name.trim(), name_ar: f.name_ar, unit: f.unit, ref_low: f.ref_low === '' ? null : Number(f.ref_low), ref_high: f.ref_high === '' ? null : Number(f.ref_high) })),
}, { preserveScroll: true }); };
</script>

<template>
    <Head :title="t('lx_tests_title')" />
    <PageHeader :title="t('lx_tests_title')" :subtitle="t('lx_tests_sub')">
        <Link href="/lab" class="btn line"><Icon name="chevd" size="sm" />{{ t('lx_back') }}</Link>
    </PageHeader>

    <div class="note info" style="margin-bottom:16px"><Icon name="info" size="sm" /><span>{{ t('lx_tests_hint') }}</span></div>

    <div v-if="!tests.length" class="card" style="padding:28px;text-align:center">
        <div class="mute">{{ t('lx_tests_none') }}</div>
        <Link href="/services/create" class="btn" style="margin-top:14px"><Icon name="plus" size="sm" />{{ t('lx_tests_add_link') }}</Link>
    </div>

    <div class="col" style="gap:12px">
        <Card v-for="s in tests" :key="s.id" acc="teal">
            <div class="row" data-test-head>
                <div style="flex:1"><b>{{ nm(s) }}</b> <span class="mute small" dir="ltr">{{ s.code }}</span>
                    <span v-if="!s.is_active" class="bd mute nodot" style="margin-inline-start:6px">{{ t('lx_inactive') }}</span>
                    <div class="small mute">{{ draft[s.id].length ? t('lx_f_count', { n: draft[s.id].length }) : t('lx_f_none') }}</div></div>
                <button type="button" class="btn line sm" data-act="toggle" @click="open[s.id] = !open[s.id]">{{ open[s.id] ? t('lx_close') : t('lx_edit') }}</button>
            </div>

            <div v-if="open[s.id]" style="margin-top:14px">
                <div v-for="(f, i) in draft[s.id]" :key="i" class="form" data-field-row style="grid-template-columns:2fr 2fr 1fr 1fr 1fr auto;align-items:end;margin-bottom:10px">
                    <div class="fld"><label>{{ t('lx_f_name') }}</label><input v-model="f.name" class="inp" name="name"><FieldError v-if="sent === s.id" :of="`fields.${i}.name`" /></div>
                    <div class="fld"><label>{{ t('lx_f_name_ar') }}</label><input v-model="f.name_ar" class="inp" name="name_ar" dir="rtl"><FieldError v-if="sent === s.id" :of="`fields.${i}.name_ar`" /></div>
                    <div class="fld"><label>{{ t('lx_f_unit') }}</label><input v-model="f.unit" class="inp" name="unit" dir="ltr"><FieldError v-if="sent === s.id" :of="`fields.${i}.unit`" /></div>
                    <div class="fld"><label>{{ t('lx_f_from') }}</label><input v-model="f.ref_low" class="inp" name="ref_low" type="number" step="any" dir="ltr"><FieldError v-if="sent === s.id" :of="`fields.${i}.ref_low`" /></div>
                    <div class="fld"><label>{{ t('lx_f_to') }}</label><input v-model="f.ref_high" class="inp" name="ref_high" type="number" step="any" dir="ltr"><FieldError v-if="sent === s.id" :of="`fields.${i}.ref_high`" /></div>
                    <button type="button" class="btn ghost sm" data-act="drop" @click="drop(s.id, i)">{{ t('lx_f_remove') }}</button>
                </div>
                <div class="row" style="gap:10px">
                    <button type="button" class="btn line sm" data-act="add" @click="add(s.id)"><Icon name="plus" size="sm" />{{ t('lx_f_add') }}</button>
                    <button type="button" class="btn sm" data-act="save" @click="save(s)"><Icon name="check" size="sm" />{{ t('lx_save_test') }}</button>
                </div>
            </div>
        </Card>
    </div>
</template>
