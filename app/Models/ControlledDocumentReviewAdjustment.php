<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

#[Fillable(['revision_id', 'actor_id', 'document_version', 'previous_review_date', 'new_review_date', 'reason', 'recorded_at'])]
class ControlledDocumentReviewAdjustment extends Model
{
    protected static function booted(): void
    {
        $deny = function (): void {
            throw ValidationException::withMessages(['controlled' => 'controlledImmutable']);
        };
        static::updating($deny);
        static::deleting($deny);
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(ControlledRevision::class, 'revision_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected function casts(): array
    {
        return [
            'document_version' => 'integer',
            'previous_review_date' => 'immutable_date',
            'new_review_date' => 'immutable_date',
            'recorded_at' => 'immutable_datetime',
        ];
    }
}
