<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { createJsonClient } from '../utilities/jsonClient.js';
import { useLocalization } from '../localization/index.js';
import TextInput from './ui/TextInput.vue';
import PdfPreviewDialog from './ui/PdfPreviewDialog.vue';

const props = defineProps({
    endpoint: { type: String, default: '' },
    scope: { type: Object, required: true },
    csrfToken: { type: String, required: true },
    disabled: { type: Boolean, default: false },
});

const { t, language } = useLocalization();
const request = createJsonClient(props.csrfToken);
const expanded = ref(false);
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const rows = ref([]);
const query = ref('');
const previewTarget = ref(null);
const pdfPreviewOpen = ref(false);
let controller;

const available = computed(() => Boolean(props.endpoint) && props.scope?.can_access_templates === true && props.scope?.company_id != null && props.scope?.site_id != null);
const siteKey = computed(() => `${props.scope?.company_id ?? ''}:${props.scope?.site_id ?? ''}:${props.endpoint}`);
const localizedName = row => row?.[language.value === 'lo' ? 'name_lo' : 'name_en'] || row?.name_en || '';
const versionTag = row => {
    const source = row?.source;
    const version = row?.version_label || `V${row?.version_number || 1}`;
    const parts = [source?.display_identifier || source?.document_code || version];
    if (source?.source_type === 'controlled' && source?.revision && !parts[0].includes(source.revision)) {
        parts.push(source.revision);
    }
    if (source?.format) {
        parts.push(source.format);
    }
    return parts.filter(Boolean).join(' · ');
};
const filteredRows = computed(() => {
    const term = query.value.trim().toLowerCase();
    if (!term) { return rows.value; }
    return rows.value.filter(row => [
        row.name_en,
        row.name_lo,
        row.purpose,
        row.source?.document_code,
        row.source?.display_identifier,
        row.source?.format,
    ].some(value => typeof value === 'string' && value.toLowerCase().includes(term)));
});

async function load() {
    if (!available.value) { return; }
    controller?.abort();
    controller = new AbortController();
    const signal = controller.signal;
    loading.value = true;
    error.value = '';
    try {
        const params = new URLSearchParams({
            scope_type: 'site',
            company_id: String(props.scope.company_id),
            site_id: String(props.scope.site_id),
            status: 'current',
            per_page: '50',
            language: language.value,
        });
        const result = await request(`${props.endpoint}?${params}`, { signal });
        if (!signal.aborted) {
            rows.value = (result.data ?? []).filter(row => row.status === 'published' && !row.is_superseded && row.download_url);
            loaded.value = true;
        }
    } catch (failure) {
        if (!signal.aborted && failure.name !== 'AbortError') {
            rows.value = [];
            error.value = 'templateRequestFailed';
        }
    } finally {
        if (!signal.aborted) {
            loading.value = false;
        }
    }
}

function closePreview() {
    pdfPreviewOpen.value = false;
    previewTarget.value = null;
}

function openPreview(row) {
    if (!row?.previewable || !row?.preview_url || props.disabled) { return; }
    previewTarget.value = row;
    pdfPreviewOpen.value = true;
}

async function toggle(event) {
    if (event.target !== event.currentTarget) { return; }
    expanded.value = event.target.open;
    if (expanded.value && !loaded.value) {
        await load();
    }
}

watch([siteKey, available], () => {
    controller?.abort();
    closePreview();
    rows.value = [];
    loaded.value = false;
    loading.value = false;
    error.value = '';
    query.value = '';
    if (expanded.value && available.value) {
        load();
    }
});

onBeforeUnmount(() => { closePreview(); controller?.abort(); });
</script>

<template>
    <details v-if="available" data-applicable-templates class="rounded-xl border border-teal-200 bg-teal-50/50 p-4" @toggle="toggle">
        <summary class="cursor-pointer text-sm font-semibold text-teal-900">{{ t('templateApplicableTitle') }}</summary>
        <div class="mt-3 flex flex-col gap-3">
            <p class="text-sm text-slate-600">{{ t('templateApplicableHelp') }}</p>
            <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ t(error) }}</p>
            <p v-else-if="loading" role="status" class="text-sm text-slate-600">{{ t('uiLoading') }}</p>
            <template v-else-if="loaded">
                <TextInput v-if="rows.length > 3" id="applicable-templates-filter" v-model="query" :label="t('templateApplicableFilter')" maxlength="100" :disabled="disabled" />
                <p v-if="!filteredRows.length" class="text-sm text-slate-600">{{ t('templateApplicableEmpty') }}</p>
                <ul v-else class="grid gap-2 sm:grid-cols-2">
                    <li v-for="row in filteredRows" :key="row.id" class="flex items-start justify-between gap-3 rounded-lg border border-slate-200 bg-white p-3 text-sm">
                        <div class="min-w-0">
                            <p class="font-medium wrap-anywhere text-slate-900">{{ localizedName(row) }}</p>
                            <p class="mt-0.5 font-mono text-xs text-slate-600 wrap-anywhere">{{ versionTag(row) }}</p>
                            <p class="mt-0.5 text-xs text-slate-500 wrap-anywhere">{{ row.purpose }}</p>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                            <button
                                v-if="row.previewable && row.preview_url"
                                type="button"
                                data-applicable-template-preview
                                :disabled="disabled"
                                class="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                                @click="openPreview(row)"
                            >
                                {{ t('storagePreview') }}
                            </button>
                            <a :href="row.download_url" :download="row.download_filename || ''" class="rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-xs font-semibold text-teal-800 hover:bg-teal-100">{{ t('storageDownload') }}</a>
                        </div>
                    </li>
                </ul>
            </template>
        </div>
        <PdfPreviewDialog
            v-if="pdfPreviewOpen && previewTarget?.preview_url"
            v-model="pdfPreviewOpen"
            :url="previewTarget.preview_url"
            :filename="previewTarget.download_filename || previewTarget.source?.original_name || 'template.pdf'"
            :title="localizedName(previewTarget)"
            :csrf-token="csrfToken"
            :allow-download="false"
        />
    </details>
</template>
