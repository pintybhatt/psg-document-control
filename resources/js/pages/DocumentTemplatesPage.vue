<script setup>
import TemplateCatalogue from '../components/TemplateCatalogue.vue';
import { useLocalization } from '../localization/index.js';
import { useWorkspace } from '../utilities/workspace.js';

defineProps({
    endpoint: { type: String, required: true },
    csrfToken: { type: String, required: true },
});

const { t } = useLocalization();
const workspace = useWorkspace();
const { selected, loading, error } = workspace;
</script>

<template>
    <section class="flex flex-col gap-4">
        <p v-if="loading" role="status">{{ t('uiLoading') }}</p>
        <p v-else-if="!selected && !error" class="rounded-xl border border-slate-200 bg-white p-6 text-sm text-slate-600">
            {{ t('adminTemplateScopeRestricted') }}
        </p>
        <TemplateCatalogue
            v-if="selected"
            :key="selected.scope_key"
            :scope="selected"
            :endpoint="endpoint"
            :csrf-token="csrfToken"
            @unauthorized="workspace.revoke"
        />
    </section>
</template>
