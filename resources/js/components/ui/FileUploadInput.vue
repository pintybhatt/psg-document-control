<script setup>
import { computed, ref, watch } from 'vue';
import { Icon } from '@iconify/vue';
import uploadIcon from '@iconify-icons/flowbite/upload-outline';
import closeIcon from '@iconify-icons/flowbite/close-outline';
import { useLocalization } from '../../localization/index.js';
import { formatFileSize } from '../../utilities/files.js';
import FormField from './FormField.vue';
import { formFieldProps } from './formFieldProps.js';

const props = defineProps({
    ...formFieldProps,
    modelValue: { type: [Object, Array], default: null },
    accept: { type: String, default: '' },
    multiple: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    clearable: { type: Boolean, default: true },
    browseLabel: { type: String, default: '' },
    changeLabel: { type: String, default: '' },
    emptyLabel: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'change']);
const { t } = useLocalization();
const input = ref(null);

const selectedFiles = computed(() => {
    if (Array.isArray(props.modelValue)) {
        return props.modelValue.filter(Boolean);
    }
    return props.modelValue ? [props.modelValue] : [];
});

const hasSelection = computed(() => selectedFiles.value.length > 0);
const hasError = computed(() => Boolean(props.errorKey || props.error));
const buttonText = computed(() => {
    if (hasSelection.value) {
        return props.changeLabel || t('uiChangeFile');
    }
    return props.browseLabel || t('uiBrowseFiles');
});
const displayName = computed(() => {
    if (!hasSelection.value) {
        return props.emptyLabel || t('uiNoFileSelected');
    }
    return selectedFiles.value.map(file => file.name).join(', ');
});
const displaySize = computed(() => {
    if (!hasSelection.value) {
        return '';
    }
    const totalBytes = selectedFiles.value.reduce((sum, file) => sum + (Number(file?.size) || 0), 0);
    return formatFileSize(totalBytes);
});

const fieldProps = computed(() => ({
    id: props.id,
    label: props.label,
    helper: props.helper,
    error: props.error,
    errorKey: props.errorKey,
    required: props.required,
}));

function handleChange(event) {
    const files = Array.from(event.target.files ?? []);
    const nextValue = props.multiple ? files : (files[0] ?? null);
    emit('update:modelValue', nextValue);
    emit('change', nextValue);
}

function clearSelection() {
    if (props.disabled) {
        return;
    }
    if (input.value) {
        input.value.value = '';
    }
    const nextValue = props.multiple ? [] : null;
    emit('update:modelValue', nextValue);
    emit('change', nextValue);
}

function openPicker() {
    if (!props.disabled) {
        input.value?.click();
    }
}

watch(() => props.modelValue, (nextValue, previousValue) => {
    const cleared = props.multiple
        ? Array.isArray(nextValue) && nextValue.length === 0 && Array.isArray(previousValue) && previousValue.length > 0
        : !nextValue && Boolean(previousValue);
    if (cleared && input.value) {
        input.value.value = '';
    }
});

defineExpose({ input, clearSelection, openPicker });
</script>

<template>
    <FormField v-bind="fieldProps" v-slot="{ controlAttrs }">
        <div
            data-file-upload
            class="flex flex-wrap items-center gap-3 rounded-lg border bg-white p-2.5 transition-colors focus-within:ring-2 focus-within:ring-teal-600/30"
            :class="[
                hasError ? 'border-red-400 focus-within:border-red-600' : 'border-slate-300 focus-within:border-teal-700 hover:border-slate-400',
                disabled ? 'cursor-not-allowed bg-slate-50 opacity-70' : '',
            ]"
        >
            <div class="relative shrink-0">
                <span
                    aria-hidden="true"
                    data-file-upload-button
                    class="inline-flex min-h-10 items-center gap-2 rounded-md bg-teal-700 px-3.5 py-2 text-sm font-semibold text-white shadow-xs transition-colors"
                    :class="disabled ? 'opacity-60' : 'hover:bg-teal-800'"
                >
                    <Icon :icon="uploadIcon" aria-hidden="true" class="size-4 shrink-0" />
                    <span>{{ buttonText }}</span>
                </span>
                <input
                    ref="input"
                    type="file"
                    v-bind="controlAttrs"
                    :accept="accept || undefined"
                    :multiple="multiple || undefined"
                    :disabled="disabled"
                    class="absolute inset-0 h-full w-full cursor-pointer opacity-0 disabled:cursor-not-allowed"
                    @change="handleChange"
                />
            </div>
            <div
                class="min-w-0 flex-1 text-sm"
                :class="!hasSelection && !disabled ? 'cursor-pointer' : ''"
                aria-live="polite"
                data-file-upload-status
                @click="!hasSelection && openPicker()"
            >
                <p class="wrap-anywhere" :class="hasSelection ? 'font-medium text-slate-900' : 'text-slate-500'">
                    {{ displayName }}
                </p>
                <p v-if="displaySize" data-file-upload-size class="text-xs text-slate-500 tabular-nums">
                    {{ displaySize }}
                </p>
            </div>
            <button
                v-if="hasSelection && clearable && !disabled"
                type="button"
                data-file-upload-clear
                class="inline-flex min-h-9 shrink-0 items-center gap-1 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-slate-700 transition-colors hover:border-slate-400 hover:bg-slate-50 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-700"
                @click="clearSelection"
            >
                <Icon :icon="closeIcon" aria-hidden="true" class="size-3.5" />
                <span>{{ t('uiClearFile') }}</span>
            </button>
        </div>
    </FormField>
</template>
