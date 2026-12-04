<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

#[Fillable(['id', 'scope_id', 'original_name', 'mime_type', 'size', 'sha256', 'uploaded_by'])]
class DocumentTemplateFile extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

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
        return ['size' => 'integer'];
    }
}
