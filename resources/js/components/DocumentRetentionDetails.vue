<script setup>
import { useLocalization } from '../localization/index.js';
import { formatDate } from '../utilities/dates.js';

defineProps({ retention: { type: Object, required: true } });
const { t } = useLocalization();
</script>

<template>
    <section class="flex flex-col gap-2 border-t border-slate-200 pt-4">
        <h3 class="font-semibold">{{ t('retentionTitle') }}</h3>
        <p>{{ t(`retention-${retention.status}`) }}</p>
        <dl v-if="retention.policy === 'fixed'" class="grid gap-2 sm:grid-cols-2">
            <div><dt class="text-sm text-slate-600">{{ t('retentionYears') }}</dt><dd>{{ retention.years }}</dd></div>
            <div><dt class="text-sm text-slate-600">{{ t('retentionBasis') }}</dt><dd>{{ t(`retention-${retention.basis}`) }}</dd></div>
            <div v-if="retention.commencement_date"><dt class="text-sm text-slate-600">{{ t('retentionCommencementDate') }}</dt><dd>{{ formatDate(retention.commencement_date) }}</dd></div>
            <div v-if="retention.eligibility_date"><dt class="text-sm text-slate-600">{{ t('retentionEligibilityDate') }}</dt><dd>{{ formatDate(retention.eligibility_date, retention.eligibility_date) }}</dd></div>
        </dl>
        <p v-if="retention.status === 'eligibility_reached'" class="text-sm text-slate-600">{{ t('retentionEligibilityHelp') }}</p>
    </section>
</template>
