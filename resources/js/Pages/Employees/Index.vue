<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Icon from '@/Components/Icon.vue';
import Pager from '@/Components/Pager.vue';
import Tile from '@/Components/Tile.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// The staff file: who works here, in which department and branch. Salaries only for the owner and the HR officer.
const props = defineProps({ rows: Object, filters: Object, departments: Array, counts: Object, tiles: Object, currency: String, can_edit: Boolean, can_salary: Boolean });
const { t, nm, pn } = useT();

const f = reactive({ q: props.filters.q, department: props.filters.department, status: props.filters.status });
let timer;
const refresh = () => router.get('/employees', { q: f.q || undefined, department: f.department || undefined, status: f.status === 'active' ? undefined : f.status }, { preserveScroll: true, preserveState: true, replace: true });
const typing = () => { clearTimeout(timer); timer = setTimeout(refresh, 300); };
const pickDept = (k) => { f.department = k === 'all' ? '' : k; refresh(); };
const pickStatus = (k) => { f.status = k; refresh(); };
const onDept = (k) => (k === 'all' ? !f.department : f.department === k);
const job = (e) => (nm(e, 'job_title') || '');
</script>

<template>
    <Head :title="t('em_title')" />
    <PageHeader :title="t('em_title')" :subtitle="t('em_sub')">
        <Link v-if="can_edit" href="/employees/create" class="btn" data-act="new"><Icon name="plus" size="sm" />{{ t('em_new') }}</Link>
    </PageHeader>

    <div class="tiles">
        <Tile :label="t('em_t_head')" :value="tiles.headcount" icon="users" color="blue" />
        <Tile v-if="can_salary" :label="t('em_t_payroll')" :value="money(tiles.payroll)" icon="wallet" color="green" :note="currency" />
        <Tile :label="t('em_t_hires')" :value="tiles.new_hires" icon="plus" color="teal" />
        <Tile v-if="tiles.expiring !== null" :label="t('em_t_docs')" :value="tiles.expiring" icon="alert" color="amber" :note="t('em_t_docs_note')" />
    </div>

    <div class="toolbar">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="f.q" class="inp" :placeholder="t('em_search')" :aria-label="t('em_search')" @input="typing"></div>
        <div class="chips">
            <button type="button" class="chip" :class="{ on: onDept('all') }" data-dept="all" @click="pickDept('all')">{{ t('em_f_all') }} <span class="n">{{ counts.all }}</span></button>
            <button v-for="d in departments" :key="d" type="button" class="chip" :class="{ on: onDept(d) }" :data-dept="d" @click="pickDept(d)">{{ t('em_dep_' + d) }} <span class="n">{{ counts[d] }}</span></button>
        </div>
        <div class="chips">
            <button v-for="s in ['active', 'left', 'all']" :key="s" type="button" class="chip" :class="{ on: f.status === s }" :data-status="s" @click="pickStatus(s)">{{ t('em_s_' + s) }}</button>
        </div>
    </div>

    <div class="tw">
        <table class="tbl">
            <thead><tr>
                <th>{{ t('em_col_employee') }}</th><th>{{ t('em_col_job') }}</th><th>{{ t('em_col_dept') }}</th><th>{{ t('em_col_branch') }}</th><th>{{ t('em_col_joined') }}</th>
                <th v-if="can_salary" class="num">{{ t('em_col_salary') }}</th>
            </tr></thead>
            <tbody>
                <tr v-for="e in rows.data" :key="e.id" data-employee :class="{ 'is-off': e.status === 'left' }">
                    <td><Link :href="`/employees/${e.id}`"><Person :name="pn(e)" :idx="e.id"><template #sub><span dir="ltr">{{ e.code }}</span>
                        <span v-if="e.has_login" class="bd info nodot" style="margin-inline-start:6px">{{ t('em_login_tag') }}</span>
                        <span v-if="e.status === 'left'" class="bd mute nodot" style="margin-inline-start:6px">{{ t('em_status_left') }}</span></template></Person></Link></td>
                    <td>{{ job(e) }}</td>
                    <td><span class="bd mute nodot">{{ t('em_dep_' + e.department) }}</span></td>
                    <td>{{ e.branch ? nm(e.branch) : '—' }}</td>
                    <td dir="ltr">{{ e.join_date }}</td>
                    <td v-if="can_salary" class="num" dir="ltr">{{ money(e.basic_salary) }}</td>
                </tr>
                <tr v-if="!rows.data.length"><td :colspan="can_salary ? 6 : 5" class="mute" style="text-align:center;padding:32px">{{ t('em_none') }}</td></tr>
            </tbody>
        </table>
        <Pager :data="rows" />
    </div>
</template>
