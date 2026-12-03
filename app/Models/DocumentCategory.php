<?php

namespace App\Models;

use Database\Factories\DocumentCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['scope_id', 'code', 'name_en', 'name_lo', 'description_en', 'description_lo', 'active', 'retention_policy', 'retention_years', 'retention_basis'])]
class DocumentCategory extends ScopedDocumentMaster
{
    /** @use HasFactory<DocumentCategoryFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return parent::casts() + ['retention_years' => 'integer'];
    }

    public function types(): HasMany
    {
        return $this->hasMany(DocumentType::class, 'category_id');
    }
}
