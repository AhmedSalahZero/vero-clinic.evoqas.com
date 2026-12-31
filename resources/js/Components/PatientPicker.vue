<script setup>
import { onBeforeUnmount, ref } from 'vue';
import Icon from '@/Components/Icon.vue';
import Person from '@/Components/Person.vue';
import { useT } from '@/composables/useT';

// Pick a patient by typing a name, phone or number. The choice is the v-model (null until chosen).
const props = defineProps({ modelValue: { type: Object, default: null }, searchUrl: { type: String, default: '/appointments/patients' } });
const emit = defineEmits(['update:modelValue']);
const { t, pn } = useT();

const q = ref('');
const results = ref([]);
const none = ref(false);      // the search is over and nobody was found
let timer; let seq = 0;

const search = () => {
    clearTimeout(timer);
    seq++;                     // an answer that is still on its way belongs to other words
    none.value = false;
    if (q.value.trim().length < 2) { results.value = []; return; }
    timer = setTimeout(async () => {
        const my = ++seq;
        const { data } = await window.axios.get(props.searchUrl, { params: { q: q.value.trim() } });
        if (my !== seq) return;
        results.value = data.patients ?? [];
        none.value = !results.value.length;
    }, 250);
};
const choose = (p) => { emit('update:modelValue', p); q.value = ''; results.value = []; };
// Esc closes the list first; the window around it stays open
const closeList = (e) => { if (!results.value.length || e.isComposing) return; e.stopPropagation(); clearTimeout(timer); seq++; results.value = []; };
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div v-if="modelValue" class="pickedpt">
        <Person :name="pn(modelValue)" :idx="modelValue.id"><template #sub><span dir="ltr">{{ [modelValue.code, modelValue.phone].filter(Boolean).join(' · ') }}</span></template></Person>
        <span class="sp"></span>
        <button type="button" class="btn ghost xs" @click="emit('update:modelValue', null)">{{ t('ap_patient_change') }}</button>
    </div>
    <div v-else class="ptsearch" @keydown.esc="closeList">
        <div class="sch"><Icon name="search" size="sm" class="ic" /><input v-model="q" class="inp" :placeholder="t('ap_patient_search')" :aria-label="t('ap_patient_search')" autocomplete="off" @input="search"></div>
        <ul v-if="results.length" class="ptresults" role="listbox">
            <li v-for="p in results" :key="p.id" role="option"><button type="button" @click="choose(p)">
                <Person :name="pn(p)" :idx="p.id"><template #sub><span dir="ltr">{{ [p.code, p.phone].filter(Boolean).join(' · ') }}</span></template></Person></button></li>
        </ul>
        <div v-else-if="none" class="hint" role="status" data-none>{{ t('pt_none_found') }}</div>
    </div>
</template>
