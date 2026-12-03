<script setup>
import DocumentApprovalPanel from './DocumentApprovalPanel.vue';
import CorrespondenceCorrection from './CorrespondenceCorrection.vue';
import DocumentStorage from './DocumentStorage.vue';
import ApplicableTemplates from './ApplicableTemplates.vue';
import { useTableSort } from '../utilities/tableSort.js';
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { formatDate, formatDateTime } from '../utilities/dates.js';
import StatusBadge from './ui/StatusBadge.vue';
import PdfPreviewDialog from './ui/PdfPreviewDialog.vue';
import DocumentRetentionDetails from './DocumentRetentionDetails.vue';
import UiButton from './ui/UiButton.vue';
import PageBackButton from './ui/PageBackButton.vue';
import ExportActions from './ui/ExportActions.vue';
import OutgoingDispatch from './OutgoingDispatch.vue';
import TextInput from './ui/TextInput.vue';
import TextareaInput from './ui/TextareaInput.vue';
import SelectInput from './ui/SelectInput.vue';
import DataTable from './ui/DataTable.vue';
import ConfirmDialog from './ui/ConfirmDialog.vue';
import ToastNotifications from './ui/ToastNotifications.vue';
import { Icon } from '@iconify/vue';
import FormHeader from './ui/FormHeader.vue';
import FormSection from './ui/FormSection.vue';
import FormActions from './ui/FormActions.vue';
import fileExportIcon from '@iconify-icons/flowbite/file-export-outline';
import tagIcon from '@iconify-icons/flowbite/tag-outline';
import penIcon from '@iconify-icons/flowbite/pen-nib-outline';
import usersIcon from '@iconify-icons/flowbite/users-group-outline';
import infoIcon from '@iconify-icons/flowbite/info-circle-outline';
import { useNotifications } from './ui/useNotifications.js';
import { useLocalization } from '../localization/index.js';
import { createJsonClient } from '../utilities/jsonClient.js';

const props = defineProps({ scope: { type: Object, required: true }, contexts: { type: Array, default: () => [] }, endpoint: { type: String, required: true }, csrfToken: { type: String, required: true }, incomingEndpoint: { type: String, default: '' }, templatesEndpoint: { type: String, default: '' }, contextKey: { type: String, default: '' }, departmentOptions: { type: Array, default: () => [] } });
const emit = defineEmits(['unauthorized', 'update:contextKey']);
const { t, language } = useLocalization();
const request = createJsonClient(props.csrfToken);
const { items, notify, dismiss } = useNotifications();
const rows = ref([]);
const types = ref([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const fields = ref({});
const previewOpen = ref(false);
const previewPath = ref('/export');
const previewUrl = computed(() => reportUrl('pdf', previewPath.value));
const previewFilename = computed(() => previewPath.value === '/export' ? 'outgoing-correspondence.pdf' : 'outgoing-correspondence-' + detail.value?.id + '.pdf');
const listError = ref('');
const namespaceId = ref('');
const automaticOfficial = ref(false);
const namespaceOptions = computed(() => [{ value: '', label: t('numberingLegacy') }, ...(detail.value?.xppl_namespaces ?? []).map(item => ({ value: item.id, label: item.prefix }))]);
const detail = ref(null);
const detailScope = ref(null);
const audits = ref([]);
const handling = ref(null);
const departmentFilter = ref('all');
const filters = reactive({ search: '', filter_status: '', type_id: '' });
const appliedFilters = reactive({ departmentFilter: 'all', search: '', filter_status: '', type_id: '' });
const editing = ref(false);
const confirmation = ref(false);
const editorElement = ref(null);
const form = reactive({});
let controller;
let lastSiteIdentity = '';
let lastLookupKey = '';
let initialNavigation = true;
let reopenCreateAfterScopeChange = false;
const contextLoading = ref(false);
const contextValid = ref(true);
const textFields = ['document_revision', 'signatory_name', 'signatory_title', 'document_date', 'subject'];
const recipientFields = ['organization', 'contact_name', 'email', 'phone', 'address'];
const recipientKinds = computed(() => ['primary', 'copy'].map(value => ({ value, label: t(`outgoingRecipient-${value}`) })));
function emptyRecipient(kind = 'primary') { return { kind, organization: '', contact_name: '', email: '', phone: '', address: '' }; }
const descriptionFields = ['description_en', 'description_lo'];
const additionalFields = ['document_revision', 'signatory_title'];
const additionalOpen = computed(() => [...additionalFields, ...descriptionFields].some(field => fields.value[field]));
function fieldProps(field) {
    return {
        id: `outgoing-${field}`,
        label: t(`outgoing-${field}`),
        type: field.endsWith('_date') ? 'date' : 'text',
        helper: field.endsWith('_date') ? t('correspondenceDocumentDateHelp') : '',
        errorKey: fields.value[field]?.[0],
        required: ['signatory_name', 'subject', 'document_date'].includes(field),
        maxlength: field === 'subject' ? 500 : field === 'document_revision' ? 30 : 255,
    };
}
const availableContexts = computed(() => props.contexts.length ? props.contexts : [props.scope]);
const siteIdentity = computed(() => `${props.scope.company_id}:${props.scope.site_id}`);
const activeScope = computed(() => detailScope.value ?? props.scope);
const canManage = computed(() => activeScope.value.permissions.includes('outgoing.drafts.manage'));
const canCreate = computed(() => {
    if (appliedFilters.departmentFilter !== 'all') {
        const selected = availableContexts.value.find(item => item.key === appliedFilters.departmentFilter) ?? props.scope;
        return selected.permissions.includes('outgoing.drafts.manage');
    }
    return availableContexts.value.some(item => item.permissions.includes('outgoing.drafts.manage'));
});
const canRegister = computed(() => activeScope.value.permissions.includes('outgoing.register') && activeScope.value.permissions.includes('numbering.issue'));
const label = item => item?.[language.value === 'lo' ? 'name_lo' : 'name_en'] || item?.name_en || '';
const typeLabel = item => automaticOfficial.value && item?.code === 'LTR' ? t('outgoingOfficialLetter') : label(item);
const needsTypeCorrection = computed(() => automaticOfficial.value && detail.value && !detail.value.registered_at && !types.value.some(item => item.id === detail.value.type_id));
const typeOptions = computed(() => [
    { value: '', label: t('uiChoose') },
    ...(needsTypeCorrection.value && !types.value.some(item => item.id === detail.value.type_id) ? [{ value: detail.value.type_id, label: t('outgoingCurrentDraftType'), disabled: true }] : []),
    ...types.value.map(item => ({ value: item.id, label: typeLabel(item) })),
]);
const filterTypeOptions = computed(() => [{ value: '', label: t('controlledAllTypes') }, ...types.value.map(item => ({ value: item.id, label: typeLabel(item) }))]);
const filterStatuses = computed(() => [{ value: '', label: t('outgoingAllStatuses') }, ...['draft', 'registered', 'dispatched', 'delivered', 'closed'].map(value => ({ value, label: t(`outgoingStatus-${value}`) }))]);
const selectedType = computed(() => types.value.find(item => String(item.id) === String(form.type_id)));
const selectedCategoryLabel = computed(() => label(selectedType.value?.category ?? (String(form.type_id) === String(detail.value?.type_id) ? detail.value?.category : null)));
const scopeDepartmentLabel = computed(() => label(activeScope.value.department) || t('siteWideDepartment'));
const authorizedDepartmentOptions = computed(() => props.departmentOptions.length ? props.departmentOptions : [{ value: props.scope.key, label: label(props.scope.department) || t('siteWideDepartment') }]);
const registerDepartmentOptions = computed(() => [{ value: 'all', label: t('reportAllUnits') }, ...authorizedDepartmentOptions.value]);
const activeOptionalFilters = computed(() => {
    if (appliedFilters.departmentFilter === 'all') { return []; }
    const option = authorizedDepartmentOptions.value.find(item => item.value === appliedFilters.departmentFilter);
    return option ? [`${t('outgoingIssuingDepartment')}: ${option.label}`] : [];
});
const departmentContext = computed({
    get: () => (detail.value && detailScope.value ? detailScope.value.key : (props.contextKey || props.scope.key)),
    set: value => {
        if (detail.value || value === (props.contextKey || props.scope.key)) { return; }
        reopenCreateAfterScopeChange = editing.value && !detail.value;
        if (reopenCreateAfterScopeChange) { contextLoading.value = true; contextValid.value = false; }
        emit('update:contextKey', value);
    },
});
const classificationOptions = computed(() => ['normal', 'confidential', 'highly_confidential'].map(value => ({ value, label: t(`confidentiality-${value}`) })));
const priorityOptions = computed(() => ['normal', 'urgent'].map(value => ({ value, label: t(`outgoingPriority-${value}`) })));
const { sort, sortParams, resetSort, trackRequest } = useTableSort();
const columns = computed(() => [
    { key: 'numbers', sortable: true, label: t('outgoingOfficialNumber'), type: 'reference' },
    { key: 'subject', sortable: true, label: t('outgoing-subject') },
    { key: 'department', sortable: true, label: t('outgoingIssuingDepartment') },
    { key: 'recipient', sortable: true, label: t('outgoingRecipient') },
    { key: 'document_date', sortable: true, label: t('outgoing-document_date'), type: 'date', align: 'center' },
    { key: 'status_label', sortable: true, label: t('uiStatus'), align: 'center' },
    { key: 'actions', label: t('rbacActions'), align: 'center' },
]);
const displayRows = computed(() => rows.value.map(item => {
    const departmentContextItem = availableContexts.value.find(ctx => (ctx.department_id ?? null) === (item.department_id ?? null));
    const departmentLabel = label(item.department ?? departmentContextItem?.department) || t('siteWideDepartment');
    const primaries = (item.recipients ?? []).filter(recipient => recipient.kind === 'primary').map(recipient => recipient.organization).filter(Boolean);
    const allRecipients = primaries.length ? primaries : (item.recipients ?? []).map(recipient => recipient.organization).filter(Boolean);
    const recipientSummary = allRecipients.length > 1 ? `${allRecipients[0]} (+${allRecipients.length - 1})` : (allRecipients[0] ?? '—');
    return {
        ...item,
        department_label: departmentLabel,
        recipient_summary: recipientSummary,
        recipient_title: allRecipients.join(', '),
        status_label: t(`outgoingStatus-${item.operations?.status ?? item.status}`),
    };
}));
async function backToList() { editing.value = false; detail.value = null; detailScope.value = null; error.value = ''; await load(); await nextTick(); document.getElementById('outgoing-list-title')?.focus(); }
function scopeData(target = activeScope.value) { return { company_id: target.company_id, site_id: target.site_id, department_id: target.department_id }; }
function listingScopeData(filterKey = appliedFilters.departmentFilter) {
    if (filterKey === 'all') {
        return { company_id: props.scope.company_id, site_id: props.scope.site_id, all_departments: 1 };
    }
    const target = availableContexts.value.find(item => item.key === filterKey) ?? props.scope;
    return { company_id: target.company_id, site_id: target.site_id, department_id: target.department_id };
}
function resolveRowScope(row) {
    if (row?.company_id != null && row?.site_id != null) {
        const match = availableContexts.value.find(item =>
            item.company_id === row.company_id
            && item.site_id === row.site_id
            && (item.department_id ?? null) === (row.department_id ?? null)
        );
        if (match) { return match; }
        return {
            ...props.scope,
            key: `${row.site_id}:${row.department_id ?? 'site'}`,
            company_id: row.company_id,
            site_id: row.site_id,
            department_id: row.department_id ?? null,
            department: row.department ?? null,
        };
    }
    return detailScope.value ?? props.scope;
}
function appliedFilterParams() {
    const { departmentFilter: _ignored, ...rest } = appliedFilters;
    return rest;
}
function listUrl() {
    return `${props.endpoint}?${new URLSearchParams(Object.entries({ ...listingScopeData(), language: language.value, page: page.value, ...appliedFilterParams(), ...sortParams.value }).filter(([, value]) => value != null && value !== ''))}`;
}
function url(path = '', target = activeScope.value) { return `${props.endpoint}${path}?${new URLSearchParams(Object.entries({ ...scopeData(target) }).filter(([, value]) => value != null && value !== ''))}`; }
function reportUrl(format, path = '/export') {
    const data = path === '/export'
        ? { ...listingScopeData(), language: language.value, ...appliedFilterParams(), ...sortParams.value, format }
        : { ...scopeData(), language: language.value, format };
    return `${props.endpoint}${path}?${new URLSearchParams(Object.entries(data).filter(([, value]) => value != null && value !== ''))}`;
}
function preview(path = '/export') { previewPath.value = path; previewOpen.value = true; }
function fail(failure) {
    if (failure.name === 'AbortError') { return; }
    fields.value = failure.fields ?? {};
    error.value = Object.values(fields.value).flat().find(value => /^(outgoing|rbac|numbering|approval)/.test(value)) ?? failure.message;
    if (!/^(outgoing|rbac|numbering|approval)/.test(error.value)) { error.value = 'rbacRequestFailed'; }
    if ([401, 403, 404, 419].includes(failure.status)) {
        rows.value = []; detail.value = null; detailScope.value = null; audits.value = []; handling.value = null; editing.value = false; confirmation.value = false; types.value = []; total.value = 0;
        if (failure.status !== 404) { resetSort(); page.value = 1; controller?.abort(); emit('unauthorized', failure); }
    }
}
async function load(signal = controller?.signal) {
    const current = trackRequest(signal);
    loading.value = true; if (error.value === listError.value) { error.value = ''; } listError.value = '';
    try { const result = await request(listUrl(), { signal }); if (current()) { rows.value = result.data; total.value = result.meta.total; } }
    catch (failure) { if (current()) { fail(failure); listError.value = error.value; rows.value = []; total.value = 0; } }
    finally { if (current()) { loading.value = false; } }
}
async function loadLookups(target = props.scope, signal = controller?.signal) {
    const result = await request(url('/lookups', target), { signal });
    if (signal?.aborted) { return null; }
    lastLookupKey = target.key;
    types.value = result.data;
    automaticOfficial.value = result.automatic_numbering ?? false;
    namespaceId.value = '';
    return result;
}
async function applyFilters() {
    Object.assign(appliedFilters, { departmentFilter: departmentFilter.value, ...filters });
    page.value = 1; error.value = '';
    await load();
}
async function resetFilters() {
    resetSort();
    departmentFilter.value = 'all';
    Object.assign(filters, { search: '', filter_status: '', type_id: '' });
    Object.assign(appliedFilters, { departmentFilter: 'all', search: '', filter_status: '', type_id: '' });
    page.value = 1; error.value = '';
    await load();
}
async function refreshCreateContext() {
    controller?.abort(); controller = new AbortController(); const signal = controller.signal;
    contextLoading.value = true; contextValid.value = false; saving.value = false; error.value = ''; fields.value = {};
    rows.value = []; total.value = 0; types.value = [];
    form.type_id = ''; form.classification = 'normal';

    try {
        const result = await loadLookups(props.scope, signal);
        if (!result || signal.aborted) { return; }
        contextValid.value = props.scope.permissions.includes('outgoing.drafts.manage');
    } catch (failure) { if (!signal.aborted) { fail(failure); } }
    finally { if (!signal.aborted) { contextLoading.value = false; } }
}
async function reset() {
    const siteChanged = lastSiteIdentity !== siteIdentity.value;
    if (reopenCreateAfterScopeChange) {
        reopenCreateAfterScopeChange = false;
        await refreshCreateContext();
        return;
    }
    if (!siteChanged) {
        if (departmentFilter.value !== 'all' && !authorizedDepartmentOptions.value.some(item => item.value === departmentFilter.value)) {
            departmentFilter.value = 'all';
            appliedFilters.departmentFilter = 'all';
            resetSort();
            page.value = 1;
        }
        if (!detail.value && !editing.value) {
            await load();
        }
        return;
    }
    lastSiteIdentity = siteIdentity.value;
    resetSort();
    lastLookupKey = '';
    departmentFilter.value = 'all';
    Object.assign(filters, { search: '', filter_status: '', type_id: '' });
    Object.assign(appliedFilters, { departmentFilter: 'all', search: '', filter_status: '', type_id: '' });
    contextLoading.value = false;
    contextValid.value = true;
    controller?.abort(); controller = new AbortController(); const signal = controller.signal;
    previewOpen.value = false; rows.value = []; types.value = []; detail.value = null; detailScope.value = null; audits.value = []; handling.value = null; editing.value = false; confirmation.value = false; error.value = ''; listError.value = ''; fields.value = {}; page.value = 1; total.value = 0; saving.value = false;
    await load(signal);
    if (signal.aborted) { return; }
    try { await loadLookups(props.scope, signal); }
    catch (failure) { if (!signal.aborted) { fail(failure); } }
    if (initialNavigation && !signal.aborted && !error.value) {
        initialNavigation = false;
        const query = new URLSearchParams(window.location.search);
        if (/^[1-9][0-9]*$/.test(query.get('record') ?? '')) { await show({ id: query.get('record') }); }
        else if (query.get('create') === '1' && canCreate.value) { await edit(true); }
    }
}
async function show(row) {
    const targetScope = resolveRowScope(row);
    detailScope.value = targetScope;
    const signal = controller.signal;
    detail.value = null; audits.value = []; handling.value = null; editing.value = false; error.value = ''; fields.value = {};
    loading.value = true;
    try {
        const result = await request(url(`/${row.id}`, targetScope), { signal });
        if (!signal.aborted) {
            detailScope.value = resolveRowScope(result.data);
            detail.value = result.data; audits.value = result.audits; handling.value = result;
            await nextTick(); document.getElementById('outgoing-detail-title')?.focus();
        }
    }
    catch (failure) { if (!signal.aborted) { fail(failure); } }
    finally { if (!signal.aborted) { loading.value = false; } }
}
async function edit(create = false) {
    if (create) { detail.value = null; detailScope.value = null; audits.value = []; handling.value = null; }
    const record = detail.value;
    for (const field of [...textFields, ...descriptionFields]) { form[field] = record?.[field] ?? ''; }
    Object.assign(form, { type_id: record?.type_id ?? '', priority: record?.priority ?? 'normal', classification: record?.classification ?? 'normal', recipients: record?.recipients?.map(item => Object.fromEntries(['kind', ...recipientFields].map(field => [field, item[field] ?? '']))) ?? [emptyRecipient()] });
    if (create && automaticOfficial.value && types.value.length === 1) { form.type_id = types.value[0].id; }
    fields.value = {}; error.value = ''; editing.value = true;
    if (create) {
        const preferredKey = appliedFilters.departmentFilter !== 'all'
            ? appliedFilters.departmentFilter
            : (props.scope.permissions.includes('outgoing.drafts.manage')
                ? props.scope.key
                : (availableContexts.value.find(item => item.permissions.includes('outgoing.drafts.manage'))?.key ?? props.scope.key));
        if (preferredKey && preferredKey !== props.scope.key) {
            reopenCreateAfterScopeChange = true;
            contextLoading.value = true;
            contextValid.value = false;
            emit('update:contextKey', preferredKey);
        } else if (lastLookupKey !== props.scope.key) {
            await refreshCreateContext();
        }
    } else if (detailScope.value && lastLookupKey !== detailScope.value.key) {
        contextLoading.value = true;
        try { await loadLookups(detailScope.value); }
        catch (failure) { fail(failure); }
        finally { contextLoading.value = false; }
    }
    await nextTick(); editorElement.value?.querySelector('h2')?.focus();
}
async function cancelEdit() {
    editing.value = false;
    if (!detail.value && !rows.value.length) { await load(); }
}
async function save() {
    if (contextLoading.value || !contextValid.value) { return; }
    if (saving.value || !canManage.value) { return; }
    const signal = controller.signal;
    const body = { ...scopeData(), ...form };
    if (detail.value) { delete body.classification; }
    saving.value = true; error.value = ''; fields.value = {};
    try {
        const result = await request(`${props.endpoint}${detail.value ? `/${detail.value.id}` : ''}`, { method: detail.value ? 'PATCH' : 'POST', body, signal });
        if (!signal.aborted) { editing.value = false; detailScope.value = resolveRowScope(result.data); await show(result.data); notify({ type: 'success', messageKey: 'outgoingSaved' }); await load(signal); }
    } catch (failure) { if (!signal.aborted) { fail(failure); await nextTick(); editorElement.value?.querySelector('[aria-invalid="true"]')?.focus(); } }
    finally { if (!signal.aborted) { saving.value = false; } }
}
async function register() {
    if (saving.value || !detail.value || !canRegister.value || needsTypeCorrection.value) { return; }
    const signal = controller.signal; const id = detail.value.id;
    saving.value = true; error.value = ''; fields.value = {};
    try {
        const result = await request(url(`/${id}/register`), { method: 'POST', body: { ...scopeData(), ...(!automaticOfficial.value && namespaceId.value ? { namespace_id: Number(namespaceId.value) } : {}) }, signal });
        if (!signal.aborted) { confirmation.value = false; await show(result.data); notify({ type: 'success', messageKey: 'outgoingRegistered' }); await load(signal); }
    } catch (failure) { if (!signal.aborted) { confirmation.value = false; fail(failure); } }
    finally { if (!signal.aborted) { saving.value = false; } }
}
async function operationSaved(record) { await show(record); await load(); }
watch(language, () => {
    if (sort.value.key && !detail.value && !editing.value) {
        page.value = 1;
        load();
    }
});
watch(() => [siteIdentity.value, props.scope.key], reset, { immediate: true });
watch(() => detail.value?.id, () => { namespaceId.value = ''; });
onBeforeUnmount(() => controller?.abort());
</script>

<template>
    <section class="flex flex-col gap-5">
        <div v-if="!editing && !detail" class="flex flex-wrap items-center justify-between gap-3"><h2 id="outgoing-list-title" tabindex="-1" class="text-lg font-semibold">{{ t('outgoingTitle') }}</h2><UiButton v-if="canCreate" :disabled="saving || loading" @click="edit(true)">{{ t('outgoingCreate') }}</UiButton></div>
        <PageBackButton v-if="editing || detail" :title="`${t('backToRegister')} · ${t('outgoingTitle')}`" :disabled="saving" @click="backToList" />
        <p v-if="error" role="alert" class="rounded-xl bg-red-50 p-4 text-red-800">{{ t(error) }}</p>
        <form v-if="!editing && !detail" class="flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-4 print:hidden" @submit.prevent="applyFilters">
            <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-[minmax(0,2fr)_minmax(0,1.1fr)_minmax(0,1.2fr)_auto]">
                <TextInput id="outgoing-search" v-model="filters.search" :label="t('outgoingSearch')" maxlength="200" />
                <SelectInput id="outgoing-filter-status" v-model="filters.filter_status" :label="t('uiStatus')" :options="filterStatuses" />
                <SelectInput id="outgoing-filter-type" v-model="filters.type_id" :label="t('documentType')" :options="filterTypeOptions" />
                <div class="flex flex-wrap gap-2 sm:col-span-2 lg:col-span-4 xl:col-span-1 xl:justify-end">
                    <UiButton type="submit" :disabled="loading || saving">{{ t('incomingApplyFilters') }}</UiButton>
                    <UiButton id="outgoing-reset-filters" variant="secondary" :disabled="loading || saving" @click="resetFilters">{{ t('controlledResetFilters') }}</UiButton>
                </div>
            </div>
            <details v-if="authorizedDepartmentOptions.length > 1" data-more-filters class="border-t border-slate-100 pt-3">
                <summary class="flex cursor-pointer flex-wrap items-center gap-2 text-sm font-medium text-teal-800">
                    <span>{{ t('moreFilters') }}</span>
                    <span v-if="activeOptionalFilters.length" data-active-filters class="rounded-full bg-teal-50 px-2.5 py-0.5 text-xs font-semibold text-teal-800 ring-1 ring-teal-200">{{ t('registerActiveFilters') }}: {{ activeOptionalFilters.join(' · ') }}</span>
                </summary>
                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <SelectInput id="outgoing-context" v-model="departmentFilter" :label="t('outgoingIssuingDepartment')" :options="registerDepartmentOptions" :disabled="loading || saving" />
                </div>
            </details>
        </form>
        <div v-if="!editing && !detail" class="flex flex-wrap items-center justify-end gap-3 print:hidden">
            <ExportActions :excel-href="reportUrl('xlsx')" :disabled="loading || saving" @preview="preview()" />
        </div>
        <DataTable v-if="!editing && !detail" v-model:page="page" v-model:sort="sort" :error="listError" :rows="displayRows" :columns="columns" :caption="t('outgoingTitle')" :loading="loading" server-side :total="total" :per-page="10" @change="load()">
            <template #cell-numbers="{ row }"><button type="button" :title="row.official_number || row.internal_number || t('controlledUnnumbered')" class="text-left font-mono font-semibold text-teal-800 hover:underline disabled:opacity-50" :disabled="saving || loading" @click="show(row)">{{ row.official_number || row.internal_number || t('controlledUnnumbered') }}</button><span v-if="row.official_number && row.internal_number" class="block font-mono text-xs text-slate-500">{{ row.internal_number }}</span></template>
            <template #cell-subject="{ row }"><button type="button" :title="row.subject" class="max-w-md text-left font-semibold wrap-anywhere text-teal-800 hover:underline disabled:opacity-50" :disabled="saving || loading" @click="show(row)">{{ row.subject }}</button></template>
            <template #cell-department="{ row }"><span class="wrap-anywhere">{{ row.department_label }}</span></template>
            <template #cell-recipient="{ row }"><span class="max-w-xs wrap-anywhere" :title="row.recipient_title">{{ row.recipient_summary }}</span></template>
            <template #cell-status_label="{ row }"><StatusBadge :status="row.operations?.status ?? row.status" :label="row.status_label" /></template>
            <template #cell-actions="{ row }"><UiButton variant="secondary" :disabled="saving || loading" @click="show(row)">{{ t('rbacDetails') }}</UiButton></template>
        </DataTable>
        <form id="outgoing-draft-form" v-if="editing" ref="editorElement" class="flex flex-col gap-5" @submit.prevent="save">
            <FormHeader :icon="fileExportIcon" :eyebrow="t('overview-outgoing')" :title="t(detail ? 'outgoingEdit' : 'outgoingCreate')" :description="t('outgoingDraftRules')">
                <p v-if="activeScope.permissions.includes('documents.attachments.manage')" class="flex items-start gap-2 text-sm text-slate-600"><Icon :icon="infoIcon" aria-hidden="true" class="mt-0.5 size-4 shrink-0 text-teal-700" />{{ t('storageDraftHelp') }}</p>
            </FormHeader>
            <ApplicableTemplates :endpoint="templatesEndpoint" :scope="activeScope" :csrf-token="csrfToken" :disabled="saving" />
            <FormSection :icon="tagIcon" :title="t('formSectionClassification')" :description="t('formSectionClassificationHelp')" :disabled="saving">
                <SelectInput id="outgoing-department" v-model="departmentContext" :label="t('outgoingIssuingDepartment')" :options="authorizedDepartmentOptions" :helper="t('documentDepartmentHelp')" :disabled="!!detail || saving" required />
                <SelectInput id="outgoing-type" v-model="form.type_id" :label="t('documentType')" :options="typeOptions" :helper="automaticOfficial ? t('outgoingOfficialTypeHelp') : undefined" :error-key="fields.type_id?.[0]" required />
                <p v-if="needsTypeCorrection" class="text-sm text-slate-600">{{ t('outgoingCorrectDraftType') }}</p>
                <p v-if="automaticOfficial && !types.length" role="status" class="text-sm text-slate-600">{{ t('outgoingOfficialTypeMissing') }}</p>
                <div class="grid gap-x-5 gap-y-4 md:col-span-2" :class="detail ? 'md:grid-cols-2' : 'md:grid-cols-3'">
                    <TextInput id="outgoing-category" :model-value="selectedCategoryLabel" :label="t('documentCategory')" :helper="t('documentCategoryHelp')" readonly />
                    <SelectInput v-if="!detail" id="outgoing-classification" v-model="form.classification" :label="t('outgoingClassification')" :options="classificationOptions" :helper="t(`confidentiality-${form.classification}-description`)" :error-key="fields.classification?.[0]" required />
                    <SelectInput id="outgoing-priority" v-model="form.priority" :label="t('outgoingPriority')" :options="priorityOptions" :error-key="fields.priority?.[0]" required />
                </div>
            </FormSection>
            <FormSection :icon="penIcon" :title="t('formSectionSignatory')" :description="t('formSectionSignatoryHelp')" :disabled="saving">
                <div class="md:col-span-2"><TextInput v-model="form.subject" v-bind="fieldProps('subject')" /></div>
                <TextInput v-for="field in ['signatory_name', 'document_date']" :key="field" v-model="form[field]" v-bind="fieldProps(field)" />
            </FormSection>
            <FormSection :icon="usersIcon" :title="t('outgoingRecipients')" :description="t('outgoingRecipientsHelp')" :columns="1">
                <div v-for="(recipient, index) in form.recipients" :key="index" class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                    <fieldset :disabled="saving" class="min-w-0">
                        <legend class="sr-only">{{ t('outgoingRecipient') }} {{ index + 1 }}</legend>
                        <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                            <div class="flex items-center gap-2" aria-hidden="true">
                                <span class="grid size-7 place-items-center rounded-full bg-teal-700 text-xs font-semibold text-white">{{ index + 1 }}</span>
                                <span class="font-medium text-slate-800">{{ t('outgoingRecipient') }} {{ index + 1 }}</span>
                                <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="recipient.kind === 'copy' ? 'bg-slate-200 text-slate-700' : 'bg-teal-100 text-teal-800'">{{ t(`outgoingRecipient-${recipient.kind}`) }}</span>
                            </div>
                            <UiButton variant="secondary" :disabled="saving" @click="form.recipients.splice(index, 1)">{{ t('outgoingRemoveRecipient') }}</UiButton>
                        </div>
                        <div class="grid gap-x-5 gap-y-4 md:grid-cols-2">
                            <SelectInput :id="`outgoing-recipient-${index}-kind`" v-model="recipient.kind" :label="t('outgoingRecipientKind')" :options="recipientKinds" :error-key="fields[`recipients.${index}.kind`]?.[0]" required />
                            <div v-for="field in recipientFields" :key="field"><TextInput :id="`outgoing-recipient-${index}-${field}`" v-model="recipient[field]" :label="t(`outgoingRecipient-${field}`)" :type="field === 'email' ? 'email' : 'text'" :required="field === 'organization'" :maxlength="field === 'address' ? 500 : field === 'phone' ? 64 : 255" :error-key="fields[`recipients.${index}.${field}`]?.[0]" /></div>
                        </div>
                    </fieldset>
                </div>
                <div class="flex flex-wrap items-center gap-2 rounded-xl border border-dashed border-slate-300 p-3"><UiButton variant="secondary" :disabled="saving || form.recipients.length >= 50" @click="form.recipients.push(emptyRecipient())">{{ t('outgoingAddPrimary') }}</UiButton><UiButton variant="secondary" :disabled="saving || form.recipients.length >= 50" @click="form.recipients.push(emptyRecipient('copy'))">{{ t('outgoingAddCopy') }}</UiButton></div>
            </FormSection>
            <FormSection collapsible :open="additionalOpen" :icon="infoIcon" :title="t('additionalInformation')" :description="t('formSectionAdditionalHelp')">
                <TextInput v-for="field in additionalFields" :key="field" v-model="form[field]" v-bind="fieldProps(field)" />
                <TextareaInput v-for="field in descriptionFields" :id="`outgoing-${field}`" :key="field" v-model="form[field]" :label="t(`outgoing-${field}`)" :error-key="fields[field]?.[0]" maxlength="5000" />
            </FormSection>
            <p v-if="contextLoading" role="status" class="text-sm text-slate-600">{{ t('documentDepartmentLoading') }}</p>
            <FormActions><UiButton variant="secondary" :disabled="saving" @click="cancelEdit">{{ t('uiCancel') }}</UiButton><UiButton type="submit" :loading="saving" :disabled="contextLoading || !contextValid">{{ t('outgoingSave') }}</UiButton></FormActions>
        </form>
        <section v-else-if="detail" class="flex flex-col gap-5 rounded-2xl border border-slate-200 bg-white p-5" aria-labelledby="outgoing-detail-title">
                <SelectInput v-if="!automaticOfficial && !detail.registered_at && detail.xppl_namespaces?.length" v-model="namespaceId" :label="t('numberingSelection')" :options="namespaceOptions" :disabled="saving || loading" />
            <div class="flex flex-wrap items-center justify-between gap-3"><h2 id="outgoing-detail-title" tabindex="-1" class="text-lg font-semibold">{{ detail.subject }}</h2><div v-if="detail.status === 'draft'" class="flex gap-3"><UiButton v-if="canManage" variant="secondary" :disabled="saving || loading" @click="edit()">{{ t('outgoingEdit') }}</UiButton><UiButton v-if="canRegister" :disabled="saving || loading || needsTypeCorrection" @click="confirmation = true">{{ t('outgoingRegister') }}</UiButton></div></div>
            <p v-if="needsTypeCorrection" role="status" class="text-sm text-slate-600">{{ t('outgoingCorrectDraftType') }}</p>
            <DocumentApprovalPanel v-if="handling?.approval_execution" :execution="handling.approval_execution" :scope="activeScope" :csrf-token="csrfToken" kind="outgoing" @failure="fail" @saved="operationSaved(detail)" />
            <CorrespondenceCorrection :key="detail.id" kind="outgoing" :record="detail" :scope="activeScope" :endpoint="endpoint" :csrf-token="csrfToken" :history="handling?.history ?? []" @failure="fail" @saved="operationSaved" />
            <div><UiButton variant="secondary" :disabled="loading || saving" @click="preview(`/${detail.id}/pdf`)">{{ t('reportPreviewDetailPdf') }}</UiButton></div>
            <dl class="grid gap-4 md:grid-cols-2">
                <div><dt class="text-sm text-slate-600">{{ t('outgoingNumber') }}</dt><dd class="font-mono">{{ detail.internal_number ?? '—' }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('outgoingOfficialNumber') }}</dt><dd class="font-mono">{{ detail.official_number ?? '—' }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('uiStatus') }}</dt><dd>{{ t(`outgoingStatus-${detail.operations?.status ?? detail.status}`) }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('outgoingIssuingDepartment') }}</dt><dd>{{ scopeDepartmentLabel }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('documentType') }}</dt><dd>{{ typeLabel(detail.type) }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('documentCategory') }}</dt><dd>{{ label(detail.category) }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('outgoingClassification') }}</dt><dd>{{ t(`confidentiality-${detail.classification}`) }}</dd></div>
                <div><dt class="text-sm text-slate-600">{{ t('outgoingPriority') }}</dt><dd>{{ t(`outgoingPriority-${detail.priority}`) }}</dd></div>
                <div v-for="field in ['signatory_name', 'document_date']" :key="field"><dt class="text-sm text-slate-600">{{ t(`outgoing-${field}`) }}</dt><dd class="whitespace-pre-wrap wrap-anywhere">{{ field.endsWith('_date') ? formatDate(detail[field]) : detail[field] || '—' }}</dd></div>
            </dl>
            <details class="rounded-xl border border-slate-200 p-4"><summary class="cursor-pointer text-sm font-semibold">{{ t('additionalInformation') }}</summary><dl class="mt-4 grid gap-4 md:grid-cols-2">
                <div v-for="field in [...textFields.filter(field => !['subject', 'signatory_name', 'document_date'].includes(field)), ...descriptionFields]" :key="field"><dt class="text-sm text-slate-600">{{ t(`outgoing-${field}`) }}</dt><dd class="whitespace-pre-wrap wrap-anywhere">{{ detail[field] || '—' }}</dd></div>
                <div v-if="detail.registered_at"><dt class="text-sm text-slate-600">{{ t('outgoingRegisteredAt') }}</dt><dd>{{ formatDateTime(detail.registered_at) }}<p class="text-sm text-slate-600">{{ t('correspondenceRegistrationDateHelp') }}</p></dd></div>
                <div v-if="detail.registered_by"><dt class="text-sm text-slate-600">{{ t('outgoingRegisteredBy') }}</dt><dd>{{ detail.registered_by }}</dd></div>
            </dl></details>
            <h3 class="font-semibold">{{ t('outgoingRecipients') }}</h3>
            <ul class="flex flex-col gap-3"><li v-for="(recipient, index) in detail.recipients" :key="index" class="rounded-xl border border-slate-200 p-3"><p class="font-medium">{{ t(`outgoingRecipient-${recipient.kind}`) }} · {{ recipient.organization }}</p><p v-for="field in recipientFields.filter(field => field !== 'organization' && recipient[field])" :key="field" class="whitespace-pre-wrap wrap-anywhere">{{ t(`outgoingRecipient-${field}`) }}: {{ recipient[field] }}</p></li></ul>
            <DocumentRetentionDetails v-if="handling?.retention" :retention="handling.retention" />
            <p v-if="detail.status === 'registered'" class="text-sm text-slate-600">{{ t('correspondenceProtectedIdentity') }}</p>
            <OutgoingDispatch v-if="detail.status === 'registered'" :key="detail.id" :record="detail" :scope="activeScope" :endpoint="endpoint" :incoming-endpoint="incomingEndpoint" :csrf-token="csrfToken" :history="handling?.history ?? []" :related-incoming="handling?.related_incoming ?? []" @failure="fail" @saved="operationSaved" />
            <DocumentStorage v-if="detail.storage_url" :key="detail.id" :endpoint="detail.storage_url" :scope="activeScope" :csrf-token="csrfToken" @failure="fail" @changed="handling?.approval_execution && operationSaved(detail)" />
            <h3 class="font-semibold">{{ t('outgoingHistory') }}</h3>
            <ul class="flex flex-col gap-2"><li v-for="audit in audits" :key="audit.id">{{ t(`outgoingAudit-${audit.action}`) }} · {{ formatDateTime(audit.created_at) }} · {{ t('outgoingActor') }} {{ audit.actor_id }}</li></ul>
        </section>
        <PdfPreviewDialog v-if="previewOpen" v-model="previewOpen" :url="previewUrl" :filename="previewFilename" :title="previewPath === '/export' ? t('outgoingTitle') : detail?.subject || t('reportPreviewDetailPdf')" :csrf-token="csrfToken" @failure="fail" />
        <ConfirmDialog v-model="confirmation" :title="t('outgoingRegister')" :message="t('outgoingRegisterConfirm')" :loading="saving" @confirm="register" />
        <ToastNotifications :items="items" @dismiss="dismiss" />
    </section>
</template>
