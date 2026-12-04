<script setup>
import { useTableSort } from '../utilities/tableSort.js';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { Icon } from '@iconify/vue';
import downloadIcon from '@iconify-icons/flowbite/download-outline';
import { createJsonClient } from '../utilities/jsonClient.js';
import { formatDateTime } from '../utilities/dates.js';
import { formatFileSize } from '../utilities/files.js';
import { useLocalization } from '../localization/index.js';
import UiButton from './ui/UiButton.vue';
import IconButton from './ui/IconButton.vue';
import StatusBadge from './ui/StatusBadge.vue';
import TextInput from './ui/TextInput.vue';
import TextareaInput from './ui/TextareaInput.vue';
import SelectInput from './ui/SelectInput.vue';
import CheckboxInput from './ui/CheckboxInput.vue';
import FormField from './ui/FormField.vue';
import FileUploadInput from './ui/FileUploadInput.vue';
import DataTable from './ui/DataTable.vue';
import FormModal from './ui/FormModal.vue';
import PdfPreviewDialog from './ui/PdfPreviewDialog.vue';
import { showSuccess } from '../utilities/alerts.js';

const props = defineProps({ scope: { type: Object, required: true }, endpoint: { type: String, required: true }, csrfToken: { type: String, required: true } });
const emit = defineEmits(['unauthorized']);
const { t, language } = useLocalization();
const request = createJsonClient(props.csrfToken);
const rows = ref([]), sources = ref([]), history = ref([]), versions = ref([]), selected = ref(null), page = ref(1), total = ref(0);
const busy = ref(false), modalView = ref(null), returnToDetails = ref(false), formMode = ref('create'), sourceMode = ref('upload');
const error = ref(''), search = ref(''), reason = ref('');
const selectedFile = ref(null), clearFile = ref(false);
const previewTarget = ref(null), pdfPreviewOpen = ref(false);
const filterSearch = ref(''), filterStatus = ref('');
const appliedFilters = reactive({ q: '', status: '' });
const form = reactive({ name_en: '', name_lo: '', description_en: '', description_lo: '', purpose: '', attachment_version_id: '' });
const canView = computed(() => props.scope.scope_type === 'site' && props.scope.can_access_templates !== false && props.scope.permissions.includes('templates.view'));
const canManage = computed(() => canView.value && props.scope.can_manage_templates === true && props.scope.permissions.includes('templates.manage'));
const canPublish = computed(() => canManage.value && props.scope.can_publish_templates === true && props.scope.permissions.includes('templates.publish'));
const { sort, sortParams, resetSort, trackRequest } = useTableSort();
const label = item => item?.[language.value === 'lo' ? 'name_lo' : 'name_en'] || item?.name_en || '';
const scopeDisplay = computed(() => [label(props.scope.company), label(props.scope.site)].filter(Boolean).join(' / ') || props.scope.scope_key);
const statusFilterOptions = computed(() => [
    { value: '', label: t('templateFilterAll') },
    { value: 'current', label: t('templateFilterCurrent') },
    ...(canManage.value ? [{ value: 'inactive', label: t('templateStatus-inactive') }] : []),
    { value: 'superseded', label: t('templateStatus-superseded') },
    { value: 'retired', label: t('templateStatus-retired') },
]);
const columns = computed(() => [
    { key: 'name', sortable: true, label: t('masterName') },
    { key: 'purpose', sortable: true, label: t('templatePurpose') },
    { key: 'version', align: 'center', label: t('templateVersion') },
    { key: 'state', sortable: true, align: 'center', label: t('uiStatus') },
    { key: 'published_at', type: 'datetime', sortable: true, align: 'center', label: t('templatePublishedAt') },
    { key: 'actions', align: 'center', label: t('rbacActions') },
]);
function statusKey(row) {
    return row.status === 'published' && row.is_superseded ? 'superseded' : row.status;
}
function versionLabel(row) {
    return row?.version_label || `V${row?.version_number || 1}`;
}
function hasTemplateFile(row) {
    return Boolean(row?.has_file || row?.template_file_id || row?.attachment_version_id);
}
function isDirectTemplate(row) {
    return row?.source_type === 'direct' || Boolean(row?.template_file_id) || row?.source?.source_type === 'direct';
}
function versionSummary(row) {
    const source = row?.source;
    const parts = [versionLabel(row)];
    if (source?.revision && (source.source_type === 'controlled' || source.document_code)) {
        parts.push(source.revision);
    }
    if (source?.format) {
        parts.push(source.format);
    }
    return parts.filter(Boolean).join(' · ') || '—';
}
function formatAndSize(source) {
    if (!source) { return '—'; }
    const parts = [source.format, formatFileSize(source.size)].filter(Boolean);
    return parts.join(' · ') || '—';
}
function documentTypeSummary(source) {
    if (!source) { return '—'; }
    const parts = [label(source.document_category), label(source.document_type)].filter(Boolean);
    return parts.join(' / ') || '—';
}
const modalTitle = computed(() => {
    if (formMode.value === 'edit') { return t('templateEditDraft'); }
    if (formMode.value === 'replace') {
        return `${t('templateReplaceVersion')} · V${(selected.value?.version_number || 1) + 1}`;
    }
    return t('templateCreate');
});
const modalSubtitle = computed(() => formMode.value === 'replace' ? t('templateReplaceSubtitle') : t('templateImmutableHelp'));
const selectedDescription = computed(() => selected.value?.[language.value === 'lo' ? 'description_lo' : 'description_en'] || '');
const canRetireSelected = computed(() => Boolean(selected.value && canManage.value && (selected.value.status === 'inactive' || (selected.value.status === 'published' && canPublish.value))));
const canPublishSelected = computed(() => Boolean(selected.value && canPublish.value && selected.value.status === 'inactive' && hasTemplateFile(selected.value)));
const publishConfirmMessage = computed(() => t(isDirectTemplate(selected.value) ? 'templatePublishDirectConfirm' : 'templatePublishConfirm'));
const displayRows = computed(() => rows.value.map(row => {
    const key = statusKey(row);
    return {
        ...row,
        code: row.source?.display_identifier || row.source?.document_code || '',
        name: row[language.value === 'lo' ? 'name_lo' : 'name_en'],
        version: versionSummary(row),
        badge_status: key,
        state: t(`templateStatus-${key}`),
    };
}));
const sourceOptions = computed(() => [
    { value: '', label: t('templateNoSource') },
    ...sources.value.map(row => ({
        value: row.id,
        label: `${row.document_code} · ${row.revision} · ${row.original_name} · v${row.version}${row.is_current_source === false ? ` · ${t('templateSourceSupersededTag')}` : ''}`,
    })),
]);
let controller;
function scopeData() { return { scope_type: props.scope.scope_type, company_id: props.scope.company_id, site_id: props.scope.site_id }; }
function url(path = '', extra = {}) {
    const params = Object.entries({ ...scopeData(), page: page.value, ...extra }).filter(([, value]) => value != null && value !== '');
    return `${props.endpoint}${path}?${new URLSearchParams(params)}`;
}
function closePreview() {
    pdfPreviewOpen.value = false;
    previewTarget.value = null;
}
function openPreview(item) {
    if (!item?.previewable || !item?.preview_url) { return; }
    previewTarget.value = item;
    pdfPreviewOpen.value = true;
}
function closeDetails() {
    if (busy.value) { return; }
    closePreview();
    modalView.value = null;
    selected.value = null;
    history.value = [];
    versions.value = [];
    error.value = '';
    reason.value = '';
}
function closeForm() {
    if (busy.value) { return; }
    selectedFile.value = null;
    clearFile.value = false;
    error.value = '';
    modalView.value = returnToDetails.value && selected.value ? 'details' : null;
}
function beginAction(action) {
    if (busy.value || !selected.value) { return; }
    reason.value = '';
    error.value = '';
    modalView.value = action;
}
function cancelAction() {
    if (busy.value) { return; }
    reason.value = '';
    error.value = '';
    modalView.value = selected.value ? 'details' : null;
}
function fail(failure) {
    if (failure.name === 'AbortError') { return; }
    error.value = Object.values(failure.fields ?? {}).flat().find(value => /^(template|storage)/.test(value)) ?? 'templateRequestFailed';
    if ([401, 403, 404, 419].includes(failure.status)) {
        closePreview();
        rows.value = []; sources.value = []; history.value = []; versions.value = []; selected.value = null; total.value = 0; modalView.value = null;
        if (failure.status !== 404) { resetSort(); controller?.abort(); emit('unauthorized', failure); }
    }
}
function handlePreviewFailure(failure) {
    if ([401, 403, 419].includes(failure?.status)) {
        closePreview();
        fail(failure);
    }
}
async function load() {
    const signal = controller.signal;
    const current = trackRequest(signal);
    busy.value = true;
    try {
        const result = await request(url('', {
            ...sortParams.value,
            language: language.value,
            ...(appliedFilters.q ? { q: appliedFilters.q } : {}),
            ...(appliedFilters.status ? { status: appliedFilters.status } : {}),
        }), { signal });
        if (current()) { rows.value = result.data; total.value = result.meta.total; }
    } catch (failure) { if (current()) { fail(failure); } }
    finally { if (current()) { busy.value = false; } }
}
async function applyFilters() {
    appliedFilters.q = filterSearch.value.trim();
    appliedFilters.status = filterStatus.value;
    page.value = 1;
    await load();
}
async function resetFilters() {
    filterSearch.value = '';
    filterStatus.value = '';
    appliedFilters.q = '';
    appliedFilters.status = '';
    page.value = 1;
    await load();
}
async function reset() {
    resetSort();
    controller?.abort(); controller = new AbortController();
    closePreview();
    rows.value = []; sources.value = []; history.value = []; versions.value = []; selected.value = null; page.value = 1; total.value = 0;
    modalView.value = null; returnToDetails.value = false; error.value = ''; reason.value = ''; search.value = '';
    selectedFile.value = null; clearFile.value = false;
    filterSearch.value = ''; filterStatus.value = ''; appliedFilters.q = ''; appliedFilters.status = '';
    Object.keys(form).forEach(key => { form[key] = ''; });
    if (!canView.value) { busy.value = false; error.value = 'adminTemplateScopeRestricted'; return; }
    await load();
}
function create() {
    Object.keys(form).forEach(key => { form[key] = ''; });
    sources.value = []; search.value = ''; selectedFile.value = null; clearFile.value = false;
    formMode.value = 'create'; sourceMode.value = 'upload';
    returnToDetails.value = false;
    selected.value = null; history.value = []; versions.value = []; error.value = '';
    modalView.value = 'form';
}
function editDraft() {
    if (!selected.value || selected.value.status !== 'inactive') { return; }
    form.name_en = selected.value.name_en ?? '';
    form.name_lo = selected.value.name_lo ?? '';
    form.description_en = selected.value.description_en ?? '';
    form.description_lo = selected.value.description_lo ?? '';
    form.purpose = selected.value.purpose ?? '';
    form.attachment_version_id = selected.value.attachment_version_id ?? '';
    sources.value = selected.value.attachment_version_id && selected.value.source ? [{
        id: selected.value.attachment_version_id,
        document_code: selected.value.source.document_code,
        revision: selected.value.source.revision,
        original_name: selected.value.source.original_name,
        version: selected.value.source.file_version,
        is_current_source: selected.value.source.is_current_source,
    }] : [];
    search.value = ''; selectedFile.value = null; clearFile.value = false;
    formMode.value = 'edit';
    sourceMode.value = selected.value.attachment_version_id ? 'controlled' : 'upload';
    returnToDetails.value = true;
    error.value = '';
    modalView.value = 'form';
}
function beginReplace() {
    if (!selected.value || selected.value.status !== 'published' || selected.value.is_superseded) { return; }
    form.name_en = selected.value.name_en ?? '';
    form.name_lo = selected.value.name_lo ?? '';
    form.description_en = selected.value.description_en ?? '';
    form.description_lo = selected.value.description_lo ?? '';
    form.purpose = selected.value.purpose ?? '';
    form.attachment_version_id = '';
    sources.value = []; search.value = ''; selectedFile.value = null; clearFile.value = false;
    formMode.value = 'replace';
    sourceMode.value = 'upload';
    returnToDetails.value = true;
    error.value = '';
    modalView.value = 'form';
}
function switchSourceMode(mode) {
    sourceMode.value = mode;
    if (mode === 'upload') {
        form.attachment_version_id = '';
    } else {
        selectedFile.value = null;
    }
    clearFile.value = false;
}
function onFileSelected(file) {
    selectedFile.value = file ?? null;
    if (selectedFile.value) {
        clearFile.value = false;
        form.attachment_version_id = '';
    }
}
async function findSources() {
    const signal = controller.signal;
    busy.value = true; error.value = ''; sources.value = []; form.attachment_version_id = '';
    try { const result = await request(url('/sources', { q: search.value }), { signal }); if (!signal.aborted) { sources.value = result.data; } }
    catch (failure) { if (!signal.aborted) { fail(failure); } }
    finally { if (!signal.aborted) { busy.value = false; } }
}
async function details(row) {
    const signal = controller.signal;
    closePreview();
    busy.value = true; error.value = ''; selected.value = null; history.value = []; versions.value = []; reason.value = '';
    try {
        const result = await request(url(`/${row.id}`), { signal });
        if (!signal.aborted) {
            selected.value = result.data;
            history.value = result.history ?? [];
            versions.value = result.versions ?? [];
            modalView.value = 'details';
        }
    } catch (failure) { if (!signal.aborted) { fail(failure); } }
    finally { if (!signal.aborted) { busy.value = false; } }
}
function buildDraftPayload() {
    const base = {
        ...scopeData(),
        name_en: form.name_en,
        name_lo: form.name_lo,
        description_en: form.description_en || null,
        description_lo: form.description_lo || null,
        purpose: form.purpose,
    };
    if (sourceMode.value === 'upload' && selectedFile.value) {
        const body = new FormData();
        Object.entries(base).forEach(([key, value]) => {
            if (value !== null && value !== undefined) { body.append(key, String(value)); }
        });
        body.append('file', selectedFile.value);
        if (formMode.value === 'edit') {
            body.append('_method', 'PATCH');
        }
        return { body, method: 'POST' };
    }

    if (formMode.value === 'edit') {
        const body = { ...base };
        if (clearFile.value) {
            body.clear_file = true;
        } else if (sourceMode.value === 'controlled') {
            body.attachment_version_id = form.attachment_version_id || null;
        }
        return { body, method: 'PATCH' };
    }

    return {
        body: {
            ...base,
            attachment_version_id: sourceMode.value === 'controlled' ? (form.attachment_version_id || null) : null,
        },
        method: 'POST',
    };
}
async function save(action = 'draft') {
    if (busy.value || !canManage.value || (action === 'publish' && !canPublish.value)) { return; }
    if ((action === 'publish' || action === 'retire') && !reason.value.trim()) {
        error.value = 'templateValidation';
        return;
    }
    const signal = controller.signal;
    busy.value = true; error.value = '';
    try {
        let targetPath = '';
        let method = 'POST';
        let body;
        if (action === 'draft') {
            if (formMode.value === 'edit') {
                targetPath = `/${selected.value.id}`;
            } else if (formMode.value === 'replace') {
                targetPath = `/${selected.value.id}/versions`;
            }
            const payload = buildDraftPayload();
            method = payload.method;
            body = payload.body;
        } else {
            targetPath = `/${selected.value.id}/${action}`;
            body = { ...scopeData(), reason: reason.value };
        }
        const result = await request(url(targetPath), { method, signal, body });
        if (!signal.aborted) {
            selectedFile.value = null; clearFile.value = false; reason.value = '';
            showSuccess(t('uiSaveSuccess'));
            await details(result.data);
            if (!signal.aborted) { await load(); }
        }
    } catch (failure) { if (!signal.aborted) { fail(failure); } }
    finally { if (!signal.aborted) { busy.value = false; } }
}
watch(language, () => { if (sort.value.key && canView.value) { page.value = 1; load(); } });
watch(() => [props.scope.scope_key, canView.value], reset, { immediate: true });
onBeforeUnmount(() => { closePreview(); controller?.abort(); });
</script>

<template>
    <section class="flex flex-col gap-4" aria-labelledby="template-title">
        <div class="flex flex-wrap items-center justify-between gap-3"><h3 id="template-title" class="font-semibold">{{ t('templateTitle') }}</h3><UiButton v-if="canManage" :disabled="busy" @click="create">{{ t('templateCreate') }}</UiButton></div>
        <p class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">{{ t('templateInactiveNotice') }}</p>
        <p v-if="error && !modalView" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ t(error) }}</p>
        <div v-if="canView" role="search" class="grid grid-cols-1 items-end gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_minmax(0,1.2fr)_auto]">
            <TextInput id="template-filter-search" v-model="filterSearch" :label="t('templateFilterSearch')" maxlength="200" :disabled="busy" @keydown.enter.prevent="applyFilters" />
            <FormField id="template-filter-status" :label="t('templateFilterStatus')" v-slot="{ controlAttrs }">
                <select v-model="filterStatus" v-bind="controlAttrs" class="ui-control" :disabled="busy" @change="applyFilters">
                    <option v-for="option in statusFilterOptions" :key="option.value" :value="option.value">{{ option.label }}</option>
                </select>
            </FormField>
            <div class="flex flex-wrap gap-2 lg:justify-end">
                <UiButton variant="secondary" :disabled="busy" @click="applyFilters">{{ t('incomingApplyFilters') }}</UiButton>
                <UiButton v-if="appliedFilters.q || appliedFilters.status" variant="secondary" :disabled="busy" @click="resetFilters">{{ t('controlledResetFilters') }}</UiButton>
            </div>
        </div>
        <DataTable v-model:page="page" v-model:sort="sort" :rows="displayRows" :columns="columns" :caption="t('templateTitle')" server-side :total="total" :per-page="10" :loading="busy" @change="load">
            <template #cell-name="{ row }">
                <span class="block font-medium wrap-anywhere">{{ row.name }}</span>
                <span v-if="row.code" class="block font-mono text-xs text-slate-500">{{ row.code }}</span>
            </template>
            <template #cell-version="{ row }"><span class="font-mono text-xs whitespace-nowrap">{{ row.version }}</span></template>
            <template #cell-state="{ row }"><StatusBadge :status="row.badge_status" :label="row.state" /></template>
            <template #cell-actions="{ row }">
                <div class="inline-flex items-center justify-center gap-2">
                    <IconButton action="view" :label="t('rbacDetails')" :disabled="busy" @click="details(row)" />
                    <a v-if="row.status === 'published' && !row.is_superseded && row.download_url" :href="row.download_url" :download="row.download_filename || ''" class="text-xs font-semibold text-teal-800 hover:underline">{{ t('storageDownload') }}</a>
                </div>
            </template>
        </DataTable>

        <FormModal v-if="modalView === 'form'" :title="modalTitle" :subtitle="modalSubtitle" :busy="busy" @close="closeForm">
            <form class="flex flex-col gap-4" @submit.prevent="save('draft')">
                <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ t(error) }}</p>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <TextInput id="template-name-en" v-model="form.name_en" :label="t('templateNameEn')" required maxlength="255" :disabled="busy" />
                    <TextInput id="template-name-lo" v-model="form.name_lo" :label="t('templateNameLo')" required maxlength="255" :disabled="busy" />
                    <TextareaInput id="template-description-en" v-model="form.description_en" :label="t('templateDescriptionEn')" maxlength="2000" :disabled="busy" />
                    <TextareaInput id="template-description-lo" v-model="form.description_lo" :label="t('templateDescriptionLo')" maxlength="2000" :disabled="busy" />
                    <div class="sm:col-span-2"><TextInput id="template-purpose" v-model="form.purpose" :label="t('templatePurpose')" :helper="t('templatePurposeHelp')" required maxlength="100" :disabled="busy" /></div>
                </div>
                <fieldset class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4" :disabled="busy">
                    <legend class="px-1 text-sm font-semibold text-slate-800">{{ t('templateFileMode') }}</legend>
                    <div class="flex flex-wrap gap-2" role="group" :aria-label="t('templateFileMode')">
                        <button type="button" data-template-source-mode="upload" :aria-pressed="sourceMode === 'upload'"
                            class="rounded-lg border px-3 py-1.5 text-sm font-medium focus-visible:outline-2 focus-visible:outline-teal-700"
                            :class="sourceMode === 'upload' ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100'"
                            @click="switchSourceMode('upload')">
                            {{ t('templateFileModeUpload') }}
                        </button>
                        <button type="button" data-template-source-mode="controlled" :aria-pressed="sourceMode === 'controlled'"
                            class="rounded-lg border px-3 py-1.5 text-sm font-medium focus-visible:outline-2 focus-visible:outline-teal-700"
                            :class="sourceMode === 'controlled' ? 'border-teal-700 bg-teal-700 text-white' : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100'"
                            @click="switchSourceMode('controlled')">
                            {{ t('templateFileModeControlled') }}
                        </button>
                    </div>
                    <div v-if="sourceMode === 'upload'" class="flex flex-col gap-3">
                        <p v-if="formMode === 'edit' && selected?.source?.original_name && !selectedFile && !clearFile" class="text-sm text-slate-700 wrap-anywhere">
                            <span class="font-medium">{{ t('templateCurrentFile') }}:</span> {{ selected.source.original_name }}
                        </p>
                        <FileUploadInput
                            id="template-file-upload"
                            :model-value="selectedFile"
                            :label="t('templateUploadFile')"
                            :helper="t('templateUploadFileHelp')"
                            accept=".docx,.doc,.xlsx,.xls,.pdf"
                            :disabled="busy"
                            @update:model-value="onFileSelected"
                        />
                        <CheckboxInput v-if="formMode === 'edit' && hasTemplateFile(selected) && !selectedFile" id="template-clear-file" v-model="clearFile" :label="t('templateRemoveFile')" :disabled="busy" />
                    </div>
                    <div v-else class="grid grid-cols-1 items-start gap-4 sm:grid-cols-[minmax(0,1fr)_auto]">
                        <TextInput id="template-source-search" v-model="search" :label="t('templateSourceSearch')" :helper="t('templateSourceHelp')" maxlength="100" :disabled="busy" />
                        <UiButton variant="secondary" class="sm:mt-7" :disabled="busy || !search.trim()" @click="findSources">{{ t('templateFindSource') }}</UiButton>
                        <div class="sm:col-span-2"><SelectInput id="template-source" v-model="form.attachment_version_id" :label="t('templateSource')" :options="sourceOptions" :disabled="busy" /></div>
                    </div>
                </fieldset>
                <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 pt-4"><UiButton variant="secondary" :disabled="busy" @click="closeForm">{{ t('uiCancel') }}</UiButton><UiButton type="submit" :loading="busy">{{ t('templateSaveDraft') }}</UiButton></div>
            </form>
        </FormModal>

        <FormModal v-if="modalView === 'details' && selected" data-template-details-modal :title="selected[language === 'lo' ? 'name_lo' : 'name_en']" :subtitle="t('templateDetailsSubtitle')" :busy="busy" size="lg" @close="closeDetails">
            <div class="flex flex-col gap-5">
                <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ t(error) }}</p>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-slate-100 px-2.5 py-0.5 font-mono text-xs font-semibold text-slate-700">{{ versionLabel(selected) }}</span>
                        <StatusBadge :status="statusKey(selected)" :label="t(`templateStatus-${statusKey(selected)}`)" />
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <UiButton v-if="canManage && selected.status === 'inactive'" variant="secondary" :disabled="busy" @click="editDraft">{{ t('templateEditDraft') }}</UiButton>
                        <UiButton v-if="canPublishSelected" data-template-open-publish :disabled="busy" @click="beginAction('publish')">{{ t('templatePublish') }}</UiButton>
                        <UiButton v-if="canManage && selected.status === 'published' && !selected.is_superseded && !selected.pending_replacement_id" variant="secondary" :disabled="busy" @click="beginReplace">{{ t('templateReplaceVersion') }}</UiButton>
                        <UiButton v-if="canManage && selected.pending_replacement_id" variant="secondary" :disabled="busy" @click="details({ id: selected.pending_replacement_id })">{{ t('templateOpenDraftReplacement') }}</UiButton>
                        <UiButton v-if="canRetireSelected" data-template-open-retire variant="secondary" :disabled="busy" @click="beginAction('retire')">{{ t('templateRetire') }}</UiButton>
                    </div>
                </div>

                <p v-if="selected.status === 'inactive'" class="rounded-lg bg-slate-50 p-3 text-sm text-slate-700">{{ t('templateDraftNotice') }}</p>
                <p v-if="selected.is_superseded" role="status" class="rounded-lg border border-purple-200 bg-purple-50 p-3 text-sm text-purple-900">{{ t('templateSupersededWarning') }}</p>

                <dl class="grid gap-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-xs font-medium text-slate-500">{{ t('templatePurpose') }}</dt><dd class="mt-0.5 font-medium text-slate-900 wrap-anywhere">{{ selected.purpose }}</dd></div>
                    <div><dt class="text-xs font-medium text-slate-500">{{ t('templateVersion') }}</dt><dd class="mt-0.5 font-mono text-slate-900">{{ versionSummary(selected) }}</dd></div>
                    <div>
                        <dt class="text-xs font-medium text-slate-500">{{ t('templateFileMode') }}</dt>
                        <dd class="mt-0.5 text-slate-900">{{ hasTemplateFile(selected) ? t(isDirectTemplate(selected) ? 'templateDirectUpload' : 'templateControlledSource') : t('templateNoSource') }}</dd>
                    </div>
                    <div><dt class="text-xs font-medium text-slate-500">{{ t('templateFileFormatSize') }}</dt><dd class="mt-0.5 font-mono text-slate-900">{{ formatAndSize(selected.source) }}</dd></div>
                    <div v-if="selected.source?.display_identifier || selected.source?.document_code"><dt class="text-xs font-medium text-slate-500">{{ t('templateCode') }}</dt><dd class="mt-0.5 font-mono font-medium text-slate-900">{{ selected.source.display_identifier || selected.source.document_code }}</dd></div>
                    <div v-if="selected.source?.document_type || selected.source?.document_category"><dt class="text-xs font-medium text-slate-500">{{ t('templateDocumentType') }}</dt><dd class="mt-0.5 text-slate-900">{{ documentTypeSummary(selected.source) }}</dd></div>
                    <div><dt class="text-xs font-medium text-slate-500">{{ t('templateApplicability') }}</dt><dd class="mt-0.5 text-slate-900 wrap-anywhere">{{ scopeDisplay }}</dd></div>
                    <div v-if="selected.source?.original_name"><dt class="text-xs font-medium text-slate-500">{{ t('templateOriginalFile') }}</dt><dd class="mt-0.5 text-slate-900 wrap-anywhere">{{ selected.source.original_name }}</dd></div>
                    <div v-if="selected.download_filename"><dt class="text-xs font-medium text-slate-500">{{ t('templateDownloadName') }}</dt><dd class="mt-0.5 font-mono text-xs text-slate-900 wrap-anywhere">{{ selected.download_filename }}</dd></div>
                    <div v-if="selected.published_at"><dt class="text-xs font-medium text-slate-500">{{ t('templatePublishedAt') }}</dt><dd class="mt-0.5 text-slate-900">{{ formatDateTime(selected.published_at) }} · {{ t('controlledActor') }} {{ selected.published_by }}</dd></div>
                    <div v-if="selected.retired_at"><dt class="text-xs font-medium text-slate-500">{{ t('templateRetiredAt') }}</dt><dd class="mt-0.5 text-slate-900">{{ formatDateTime(selected.retired_at) }} · {{ t('controlledActor') }} {{ selected.retired_by }}</dd></div>
                    <div v-if="selected.retirement_reason" class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">{{ t('templateRetirementReason') }}</dt><dd class="mt-0.5 whitespace-pre-wrap text-slate-900 wrap-anywhere">{{ selected.retirement_reason }}</dd></div>
                    <div v-if="selectedDescription" class="sm:col-span-2"><dt class="text-xs font-medium text-slate-500">{{ t('templateDescription') }}</dt><dd class="mt-0.5 whitespace-pre-wrap text-slate-900 wrap-anywhere">{{ selectedDescription }}</dd></div>
                </dl>

                <div data-template-file-actions class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h4 class="text-sm font-semibold text-slate-800">{{ t('templateFileActions') }}</h4>
                        <p class="text-xs text-slate-600">{{ t(!hasTemplateFile(selected) ? 'templateNoSource' : isDirectTemplate(selected) ? 'templateFileAttached' : 'templateSourceReferenced') }}</p>
                    </div>
                    <div v-if="(selected.previewable && selected.preview_url) || (selected.status === 'published' && selected.download_url)" class="flex flex-wrap items-center gap-2">
                        <UiButton v-if="selected.previewable && selected.preview_url" data-template-preview variant="secondary" :disabled="busy" @click="openPreview(selected)">{{ t('templatePreviewFile') }}</UiButton>
                        <a v-if="selected.status === 'published' && selected.download_url" :href="selected.download_url" :download="selected.download_filename || ''" class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-teal-700 bg-teal-700 px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700">
                            <Icon :icon="downloadIcon" aria-hidden="true" class="size-4 shrink-0" />
                            <span>{{ t('templateDownload') }}</span>
                        </a>
                    </div>
                    <p v-if="hasTemplateFile(selected) && !selected.previewable && selected.status !== 'retired'" class="text-xs text-slate-500">{{ t('templatePreviewDownloadOnlyNote') }}</p>
                </div>

                <details v-if="versions.length > 1" data-template-version-history class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-teal-900 select-none">{{ t('templateVersionHistory') }} ({{ versions.length }})</summary>
                    <ul class="mt-3 flex flex-col gap-2">
                        <li v-for="item in versions" :key="item.id" class="flex flex-wrap items-center justify-between gap-2 rounded-lg border px-3 py-2 text-sm" :class="item.id === selected.id ? 'border-teal-200 bg-teal-50/60' : 'border-slate-200 bg-white'">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-semibold">{{ versionLabel(item) }}</span>
                                <StatusBadge :status="statusKey(item)" :label="t(`templateStatus-${statusKey(item)}`)" />
                                <span v-if="item.source?.original_name" class="text-slate-600 wrap-anywhere">{{ item.source.original_name }}</span>
                                <span v-if="item.published_at" class="text-xs text-slate-500">{{ formatDateTime(item.published_at) }}</span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2">
                                <UiButton v-if="item.id !== selected.id" variant="secondary" :disabled="busy" @click="details(item)">{{ t('rbacDetails') }}</UiButton>
                                <UiButton v-if="item.previewable && item.preview_url && item.id !== selected.id" variant="secondary" :disabled="busy" @click="openPreview(item)">{{ t('templatePreviewFile') }}</UiButton>
                                <a v-if="item.status === 'published' && item.download_url" :href="item.download_url" :download="item.download_filename || ''" class="text-xs font-semibold text-teal-800 hover:underline">{{ t('storageDownload') }}</a>
                            </div>
                        </li>
                    </ul>
                </details>

                <details data-template-activity-history class="rounded-xl border border-slate-200 bg-slate-50/70 p-4">
                    <summary class="cursor-pointer text-sm font-semibold text-teal-900 select-none">{{ t('templateActivityHistory') }} ({{ history.length }})</summary>
                    <p v-if="!history.length" class="mt-3 text-sm text-slate-500">{{ t('templateNoActivityHistory') }}</p>
                    <ul v-else class="mt-3 flex flex-col gap-2">
                        <li v-for="entry in history" :key="entry.key ?? entry.id" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
                            <p class="font-medium text-slate-800">{{ t(`templateHistory-${entry.action}`) }} · {{ formatDateTime(entry.created_at) }} · {{ t('controlledActor') }} {{ entry.actor_id }}</p>
                            <p v-if="entry.reason" class="mt-1 whitespace-pre-wrap text-slate-600 wrap-anywhere">{{ entry.reason }}</p>
                        </li>
                    </ul>
                </details>

                <div class="flex justify-end border-t border-slate-200 pt-4">
                    <UiButton variant="secondary" :disabled="busy" @click="closeDetails">{{ t('uiClose') }}</UiButton>
                </div>
            </div>
        </FormModal>

        <FormModal v-if="(modalView === 'publish' || modalView === 'retire') && selected" :data-template-action-modal="modalView" :title="t(modalView === 'publish' ? 'templatePublish' : 'templateRetire')" :subtitle="`${selected[language === 'lo' ? 'name_lo' : 'name_en']} · ${versionLabel(selected)}`" :busy="busy" size="md" @close="cancelAction">
            <form class="flex flex-col gap-4" @submit.prevent="save(modalView)">
                <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ t(error) }}</p>
                <p v-if="modalView === 'publish'" class="rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm text-teal-900">{{ publishConfirmMessage }}</p>
                <p v-else role="alert" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">{{ t('templateRetireConfirm') }}</p>
                <TextareaInput
                    :id="modalView === 'publish' ? 'template-publish-reason' : 'template-retire-reason'"
                    v-model="reason"
                    :label="t(modalView === 'publish' ? 'templatePublishReason' : 'controlledReason')"
                    required
                    maxlength="2000"
                    :disabled="busy"
                />
                <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 pt-4">
                    <UiButton variant="secondary" :disabled="busy" @click="cancelAction">{{ t('uiCancel') }}</UiButton>
                    <UiButton type="submit" :variant="modalView === 'retire' ? 'danger' : 'primary'" :loading="busy" :disabled="busy || !reason.trim()">{{ t(modalView === 'publish' ? 'templatePublish' : 'templateRetire') }}</UiButton>
                </div>
            </form>
        </FormModal>

        <PdfPreviewDialog
            v-if="pdfPreviewOpen && previewTarget?.preview_url"
            v-model="pdfPreviewOpen"
            :url="previewTarget.preview_url"
            :filename="previewTarget.download_filename || previewTarget.source?.original_name || 'template.pdf'"
            :title="`${previewTarget[language === 'lo' ? 'name_lo' : 'name_en']} · ${versionLabel(previewTarget)}`"
            :csrf-token="csrfToken"
            :allow-download="false"
            @failure="handlePreviewFailure"
        />
    </section>
</template>
