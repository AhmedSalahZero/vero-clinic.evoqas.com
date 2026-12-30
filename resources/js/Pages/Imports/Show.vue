<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import PageHeader from '@/Components/PageHeader.vue';
import Card from '@/Components/Card.vue';
import Tile from '@/Components/Tile.vue';
import Icon from '@/Components/Icon.vue';
import { useT } from '@/composables/useT';
import { money } from '@/lib/format';

// Importing a list from Excel or CSV in three steps: a template to fill in, an upload that is only CHECKED (nothing is saved), and a confirmation that adds the new rows.
const props = defineProps({ type: String, columns: Array, preview: Object, batches: Array, result: Object, max_rows: Number });
const { t, nm } = useT();
const page = usePage();

const BACK = { patients: '/patients', services: '/services', opening: '/opening-balances' };
const file = ref(null);
const busy = ref(false);
const err = computed(() => page.props.errors?.file);

const upload = () => {
    if (!file.value || busy.value) return;
    busy.value = true;
    router.post(`/imports/${props.type}/preview`, { file: file.value }, { forceFormData: true, onFinish: () => (busy.value = false) });
};
const commit = () => {
    if (busy.value) return;
    busy.value = true;
    router.post(`/imports/${props.type}/commit`, { token: props.preview.token }, { onFinish: () => (busy.value = false) });
};

const STATUS = { new: 'ok', duplicate: 'warn', error: 'bad' };
const errorText = (e) => t('im_e_' + e.e, { col: t('im_col_' + e.col) });
const kindName = (r) => (r.data.patient ? nm(r.data.patient) : r.data.name || '');
/** What a row says, by kind of list. */
const summary = (r) => {
    const d = r.data;
    if (props.type === 'patients') return [nm(d) || '—', d.phone, d.gender ? t('im_g_' + String(d.gender).toLowerCase()) : ''].filter(Boolean).join(' · ');
    if (props.type === 'services') return [d.name || '—', d.category ? t('im_cat_' + d.category) : '', d.price !== null && d.price !== undefined ? money(d.price) : ''].filter(Boolean).join(' · ');

    return [d.kind ? t('im_k_' + d.kind) : '—', kindName(r), d.amount ? money(d.amount) : d.cost ? money(d.cost) : ''].filter(Boolean).join(' · ');
};
const canCommit = computed(() => props.type !== 'opening' && props.preview && !props.preview.fatal && props.preview.counts.new > 0);
const canUse = computed(() => props.type === 'opening' && props.preview && !props.preview.fatal && props.preview.counts.new > 0);
</script>

<template>
    <Head :title="t('im_title_' + type)" />
    <PageHeader :title="t('im_title_' + type)" :subtitle="t('im_sub_' + type)">
        <Link :href="BACK[type]" class="btn line"><Icon name="chevd" size="sm" />{{ t('im_back_' + type) }}</Link>
    </PageHeader>

    <div v-if="result" class="note" style="margin-bottom:16px" data-result><Icon name="check" size="sm" />
        <span>{{ t('im_result', { n: result.added, d: result.duplicate, e: result.error, file: result.file }) }}</span></div>

    <!-- 1 and 2: the template and the upload -->
    <template v-if="!preview">
        <div class="grid g-21">
            <Card :title="t('im_step1')" acc="blue" data-card="template">
                <p class="mute small" style="margin-bottom:10px">{{ t('im_step1_hint') }}</p>
                <a :href="`/imports/${type}/template`" class="btn line" data-act="template"><Icon name="download" size="sm" />{{ t('im_download') }}</a>
                <div class="tw"><table class="tbl dense" style="margin-top:14px"><tbody>
                    <tr v-for="c in columns" :key="c.key" data-column><td><b>{{ t('im_col_' + c.key) }}</b><span v-if="c.required" class="neg"> *</span></td><td class="small mute">{{ t('im_note_' + type + '_' + c.key) }}</td></tr>
                </tbody></table></div>
            </Card>
            <Card :title="t('im_step2')" acc="green" data-card="upload">
                <p class="mute small" style="margin-bottom:10px">{{ t('im_step2_hint', { n: max_rows }) }}</p>
                <input class="inp" type="file" name="file" :aria-label="t('im_h_file')" accept=".xlsx,.csv,.txt" data-file @change="file = $event.target.files[0]">
                <div v-if="err" class="err" data-error>{{ err }}</div>
                <button type="button" class="btn" style="margin-top:12px" data-act="upload" :disabled="!file || busy" @click="upload"><Icon name="check" size="sm" />{{ t('im_check') }}</button>
                <p class="hint" style="margin-top:10px">{{ t('im_nothing_saved') }}</p>
            </Card>
        </div>

        <Card v-if="batches.length" :title="t('im_history')" acc="violet" pad0 style="margin-top:16px" data-card="history">
            <div class="tw"><table class="tbl dense"><thead><tr><th>{{ t('im_h_file') }}</th><th class="num">{{ t('im_h_added') }}</th><th class="num">{{ t('im_h_dup') }}</th><th class="num">{{ t('im_h_err') }}</th><th>{{ t('im_h_by') }}</th></tr></thead>
                <tbody><tr v-for="b in batches" :key="b.id" data-batch><td>{{ b.filename }}<div class="xs mute" dir="ltr">{{ b.at }}</div></td><td class="num">{{ b.added }}</td><td class="num">{{ b.duplicate }}</td><td class="num">{{ b.error }}</td><td>{{ b.by }}</td></tr></tbody></table></div>
        </Card>
    </template>

    <!-- 3: what was found, before anything is saved -->
    <template v-else>
        <div class="row wrap" style="gap:10px;margin-bottom:12px"><b>{{ preview.filename }}</b><Link :href="`/imports/${type}`" class="btn ghost sm" data-act="again">{{ t('im_other_file') }}</Link></div>

        <div v-if="preview.fatal" class="note bad" data-fatal style="margin-bottom:16px"><Icon name="alert" size="sm" />
            <span>{{ t('im_fatal_' + preview.fatal) }}<template v-if="preview.missing.length"> {{ preview.missing.map((k) => t('im_col_' + k)).join(', ') }}</template></span></div>

        <template v-else>
            <div class="tiles" data-tiles>
                <Tile :label="t('im_new')" :value="preview.counts.new" icon="plus" color="green" data-tile="new" />
                <Tile :label="t('im_duplicate')" :value="preview.counts.duplicate" icon="users" color="amber" data-tile="duplicate" />
                <Tile :label="t('im_error')" :value="preview.counts.error" icon="alert" color="red" data-tile="error" />
                <Tile :label="t('im_total')" :value="preview.counts.total" icon="folder" color="blue" data-tile="total" />
            </div>
            <div v-if="preview.ignored.length" class="hint" style="margin-bottom:10px" data-ignored>{{ t('im_ignored', { cols: preview.ignored.join(', ') }) }}</div>

            <div class="row wrap" style="gap:10px;margin-bottom:12px">
                <button v-if="canCommit" type="button" class="btn" data-act="commit" :disabled="busy" @click="commit"><Icon name="check" size="sm" />{{ t('im_add', { n: preview.counts.new }) }}</button>
                <Link v-if="canUse" :href="`/opening-balances?import=${preview.token}`" class="btn" data-act="use"><Icon name="check" size="sm" />{{ t('im_use', { n: preview.counts.new }) }}</Link>
                <span v-if="preview.counts.duplicate" class="small mute">{{ t('im_dup_left_out') }}</span>
            </div>

            <div class="tw">
                <table class="tbl dense">
                    <thead><tr><th class="num">{{ t('im_row') }}</th><th>{{ t('im_status') }}</th><th>{{ t('im_what') }}</th><th>{{ t('im_why') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="r in preview.rows" :key="r.line" data-row :data-status="r.status">
                            <td class="num" dir="ltr">{{ r.line }}</td>
                            <td><span class="bd nodot" :class="STATUS[r.status]">{{ t('im_s_' + r.status) }}</span></td>
                            <td>{{ summary(r) }}</td>
                            <td class="small"><span v-for="(e, i) in r.errors" :key="i" class="neg" data-err style="display:block">{{ errorText(e) }}</span><span v-if="r.note" class="mute" data-note>{{ t('im_note_' + r.note) }}</span></td>
                        </tr>
                    </tbody>
                </table>
                <div v-if="preview.hidden" class="mute small" style="padding:10px" data-more>{{ t('im_more', { n: preview.hidden }) }}</div>
            </div>
        </template>
    </template>
</template>
