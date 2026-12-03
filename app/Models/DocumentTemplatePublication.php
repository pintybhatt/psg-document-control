<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;

#[Fillable(['template_id', 'attachment_version_id', 'template_file_id', 'approval_submission_id', 'supersedes_publication_id', 'version_number', 'published_by', 'published_at', 'reason', 'snapshot'])]
class DocumentTemplatePublication extends Model
{
    /** @return BelongsTo<DocumentTemplateFile, $this> */
    public function templateFile(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplateFile::class, 'template_file_id');
    }

    /** @return HasOne<self, $this> */
    public function supersededBy(): HasOne
    {
        return $this->hasOne(self::class, 'supersedes_publication_id');
    }

    protected static function booted(): void
    {
        $deny = function (): void {
            throw ValidationException::withMessages(['template' => 'templateImmutable']);
        };
        static::updating($deny);
        static::deleting($deny);
    }

    protected function casts(): array
    {
        return ['published_at' => 'immutable_datetime', 'snapshot' => 'array', 'version_number' => 'integer'];
    }
}
