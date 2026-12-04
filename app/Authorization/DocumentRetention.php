<?php

namespace App\Authorization;

use App\Models\ControlledDocument;
use App\Models\DocumentCategory;
use App\Models\IncomingCorrespondence;
use App\Models\OutgoingCorrespondence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DocumentRetention
{
    public const FIELDS = ['retention_policy', 'retention_years', 'retention_basis'];

    private const BUSINESS_TIMEZONE = 'Asia/Vientiane';

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'retention_policy' => ['required', Rule::in(['unconfigured', 'fixed', 'permanent'])],
            'retention_years' => ['nullable', 'required_if:retention_policy,fixed', 'prohibited_unless:retention_policy,fixed', 'integer', 'between:1,999'],
            'retention_basis' => ['nullable', 'required_if:retention_policy,fixed', 'prohibited_unless:retention_policy,fixed', Rule::in(['registration_date', 'document_date'])],
        ];
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function configuration(array $data): array
    {
        $policy = array_intersect_key($data, array_flip(self::FIELDS));
        if ($policy === []) {
            return [];
        }

        return Validator::make($policy, self::rules())->validate() + ['retention_years' => null, 'retention_basis' => null];
    }

    /** @return array{retention_policy: string, retention_years: ?int, retention_basis: ?string, commencement_date: ?string}|null */
    public static function capture(ControlledDocument|IncomingCorrespondence|OutgoingCorrespondence $record): ?array
    {
        $category = DocumentCategory::query()->whereKey($record->type->category_id)->sharedLock()->firstOrFail();
        if ($category->retention_policy === 'unconfigured') {
            return null;
        }

        $date = $category->retention_basis === 'document_date' ? match (true) {
            $record instanceof IncomingCorrespondence => $record->correspondence_date?->toDateString(),
            $record instanceof OutgoingCorrespondence => $record->document_date?->toDateString(),
            default => null,
        } : null;

        return $category->only(self::FIELDS) + ['commencement_date' => $date];
    }

    /** @return array{policy: string, status: string, years: ?int, basis: ?string, commencement_date: ?string, eligibility_date: ?string} */
    public static function summarize(ControlledDocument|IncomingCorrespondence|OutgoingCorrespondence $record): array
    {
        $snapshot = $record->retention_snapshot;
        $policy = $snapshot['retention_policy'] ?? 'unconfigured';
        $basis = $snapshot['retention_basis'] ?? null;
        $years = $snapshot['retention_years'] ?? null;
        $date = null;
        $eligibility = null;
        $status = $policy;

        if ($policy === 'fixed') {
            $date = match ($basis) {
                'registration_date' => $record->registered_at?->toImmutable()->setTimezone(self::BUSINESS_TIMEZONE)->toDateString(),
                'document_date' => $record instanceof ControlledDocument
                    ? $record->revisions()->where('revision_number', 0)->whereNotNull('released_at')->first(['issue_date'])?->issue_date?->toDateString()
                    : ($snapshot['commencement_date'] ?? null),
                default => null,
            };
            $eligibility = $date === null || ! is_int($years) || $years < 1
                ? null : CarbonImmutable::parse($date, self::BUSINESS_TIMEZONE)->addYearsNoOverflow($years);
            $status = match (true) {
                $eligibility === null => 'awaiting_commencement',
                $eligibility->isAfter(today(self::BUSINESS_TIMEZONE)) => 'in_progress',
                default => 'eligibility_reached',
            };
        }

        return ['policy' => $policy, 'status' => $status, 'years' => $years, 'basis' => $basis,
            'commencement_date' => $date, 'eligibility_date' => $eligibility?->toDateString()];
    }
}
