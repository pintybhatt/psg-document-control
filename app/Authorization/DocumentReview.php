<?php

namespace App\Authorization;

use App\Models\ControlledDocument;
use App\Models\ControlledDocumentReview;
use App\Models\ControlledDocumentReviewAdjustment;
use App\Models\ControlledRevision;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class DocumentReview
{
    public const BUSINESS_TIMEZONE = 'Asia/Vientiane';

    public const DUE_SOON_DAYS = 30;

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today(self::BUSINESS_TIMEZONE);
    }

    public static function nextDateFromCompletion(CarbonInterface $recordedAt, int $intervalMonths): CarbonImmutable
    {
        return CarbonImmutable::parse(
            $recordedAt->toImmutable()->setTimezone(self::BUSINESS_TIMEZONE)->toDateString(),
            self::BUSINESS_TIMEZONE
        )->addMonthsNoOverflow($intervalMonths);
    }

    public static function effectiveReviewDate(ControlledRevision $revision): ?CarbonImmutable
    {
        $latestReview = ControlledDocumentReview::query()
            ->where('revision_id', $revision->id)
            ->orderByDesc('document_version')
            ->orderByDesc('id')
            ->first(['document_version', 'next_review_date']);
        $latestAdjustment = ControlledDocumentReviewAdjustment::query()
            ->where('revision_id', $revision->id)
            ->orderByDesc('document_version')
            ->orderByDesc('id')
            ->first(['document_version', 'new_review_date']);

        if ($latestAdjustment && ($latestReview === null || $latestAdjustment->document_version > $latestReview->document_version)) {
            return CarbonImmutable::parse($latestAdjustment->new_review_date->format('Y-m-d'), self::BUSINESS_TIMEZONE);
        }

        if ($latestReview?->next_review_date !== null) {
            return CarbonImmutable::parse($latestReview->next_review_date->format('Y-m-d'), self::BUSINESS_TIMEZONE);
        }

        return $revision->review_date
            ? CarbonImmutable::parse($revision->review_date->format('Y-m-d'), self::BUSINESS_TIMEZONE)
            : null;
    }

    public static function effectiveReviewDateSql(string $revisionAlias = 'released'): string
    {
        return "CASE WHEN COALESCE((SELECT MAX(adj.document_version) FROM controlled_document_review_adjustments adj WHERE adj.revision_id = {$revisionAlias}.id), 0) > COALESCE((SELECT MAX(rev.document_version) FROM controlled_document_reviews rev WHERE rev.revision_id = {$revisionAlias}.id), 0) THEN (SELECT adj.new_review_date FROM controlled_document_review_adjustments adj WHERE adj.revision_id = {$revisionAlias}.id ORDER BY adj.document_version DESC, adj.id DESC LIMIT 1) ELSE COALESCE((SELECT rev.next_review_date FROM controlled_document_reviews rev WHERE rev.revision_id = {$revisionAlias}.id ORDER BY rev.document_version DESC, rev.id DESC LIMIT 1), {$revisionAlias}.review_date) END";
    }

    /** @return array{status: string, policy_enabled: bool, interval_months: ?int, baseline: ?string, next_review_date: ?string, due_soon_days: int, eligible_for_adjustment: bool} */
    public static function summarize(ControlledDocument $record): array
    {
        $record->loadMissing(['type', 'currentRevision']);
        $policyEnabled = (bool) $record->type->review_enabled;
        $intervalMonths = $policyEnabled ? $record->type->review_interval_months : null;
        $baseline = $policyEnabled ? $record->type->review_baseline : null;
        $revision = $record->status === 'current' ? $record->currentRevision : null;
        $nextReviewDate = $revision?->released_at !== null ? self::effectiveReviewDate($revision) : null;
        $today = self::today();

        if ($record->status === 'draft') {
            $status = $policyEnabled ? 'awaiting_commencement' : 'not_required';
        } elseif ($record->status !== 'current' || $revision === null || $revision->released_at === null) {
            $status = 'not_required';
        } elseif ($nextReviewDate === null) {
            $status = $policyEnabled ? 'awaiting_commencement' : 'not_required';
        } elseif ($nextReviewDate->isBefore($today)) {
            $status = 'overdue';
        } elseif ($nextReviewDate->lessThanOrEqualTo($today->addDays(self::DUE_SOON_DAYS))) {
            $status = 'due_soon';
        } else {
            $status = 'current';
        }

        return [
            'status' => $status,
            'policy_enabled' => $policyEnabled,
            'interval_months' => $intervalMonths,
            'baseline' => $baseline,
            'next_review_date' => $nextReviewDate?->toDateString(),
            'due_soon_days' => self::DUE_SOON_DAYS,
            'eligible_for_adjustment' => $record->status === 'current' && $revision?->released_at !== null && $nextReviewDate !== null,
        ];
    }
}
