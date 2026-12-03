<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

#[Fillable(['scope_id', 'name_en', 'name_lo', 'description_en', 'description_lo', 'purpose', 'attachment_version_id', 'template_file_id', 'replaces_template_id', 'version_number', 'status', 'created_by', 'retired_by', 'retired_at', 'retirement_reason'])]
class DocumentTemplate extends Model
{
    /** @return HasOne<DocumentTemplatePublication, $this> */
    public function publication(): HasOne
    {
        return $this->hasOne(DocumentTemplatePublication::class, 'template_id');
    }

    /** @return BelongsTo<DocumentTemplateFile, $this> */
    public function templateFile(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplateFile::class, 'template_file_id');
    }

    /** @return BelongsTo<self, $this> */
    public function replacesTemplate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_template_id');
    }

    /** Publication is additive; existing catalogue state and audit rows remain unchanged. */
    public function catalogueStatus(): string
    {
        return $this->status === 'retired' ? 'retired' : ($this->publication !== null ? 'published' : 'inactive');
    }

    public function hasFile(): bool
    {
        return $this->template_file_id !== null || $this->attachment_version_id !== null;
    }

    public function sourceType(): string
    {
        if ($this->template_file_id !== null) {
            return 'direct';
        }
        if ($this->attachment_version_id !== null) {
            return 'controlled';
        }

        return 'none';
    }

    protected static function booted(): void
    {
        static::updating(function (self $template): void {
            $wasInactive = $template->getRawOriginal('status') === 'inactive';
            $isPublished = DocumentTemplatePublication::query()->where('template_id', $template->id)->exists();

            if ($wasInactive && $template->status === 'inactive' && ! $isPublished) {
                if ($template->isDirty(['id', 'scope_id', 'created_by', 'created_at', 'version_number', 'replaces_template_id', 'retired_by', 'retired_at', 'retirement_reason'])) {
                    throw ValidationException::withMessages(['template' => 'templateImmutable']);
                }

                return;
            }

            if (! $wasInactive || $template->status !== 'retired'
                || $template->isDirty(['id', 'scope_id', 'name_en', 'name_lo', 'description_en', 'description_lo', 'purpose', 'attachment_version_id', 'template_file_id', 'replaces_template_id', 'version_number', 'created_by', 'created_at'])) {
                throw ValidationException::withMessages(['template' => 'templateImmutable']);
            }
        });
        static::deleting(function (): void {
            throw ValidationException::withMessages(['template' => 'templateImmutable']);
        });
    }

    protected function casts(): array
    {
        return ['retired_at' => 'immutable_datetime', 'version_number' => 'integer'];
    }
}
