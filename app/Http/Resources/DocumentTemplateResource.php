<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $values = $this->resource->only([
            'id',
            'scope_id',
            'name_en',
            'name_lo',
            'description_en',
            'description_lo',
            'purpose',
            'attachment_version_id',
            'template_file_id',
            'replaces_template_id',
            'version_number',
            'created_by',
            'retired_by',
            'retired_at',
            'retirement_reason',
        ]);
        $values['version_number'] = max(1, (int) ($values['version_number'] ?? 1));
        $values['version_label'] = 'V'.$values['version_number'];
        $values['source_type'] = $this->resource->sourceType();
        $values['has_file'] = $this->resource->hasFile();
        $values['status'] = $this->resource->catalogueStatus();
        $values['published_by'] = $this->publication?->published_by;
        $values['published_at'] = $this->publication?->published_at?->toISOString();
        $source = $this->resource->getAttribute('source_metadata');
        $values['source'] = is_array($source) ? $source : null;
        $values['is_current'] = $values['status'] === 'published' && is_array($source) && ($source['is_current_source'] ?? false) === true;
        $values['is_superseded'] = $values['status'] === 'published' && is_array($source) && ($source['is_current_source'] ?? false) === false;
        $values['pending_replacement_id'] = $this->resource->getAttribute('pending_replacement_id');
        $previewable = (bool) $this->resource->getAttribute('can_preview');
        $values['previewable'] = $previewable;
        if ($previewable) {
            $values['preview_url'] = route('api.v1.templates.preview', ['template' => $this->id] + $request->only(['scope_type', 'company_id', 'site_id']), false);
        }
        if ($values['status'] === 'published') {
            $values['download_url'] = route('api.v1.templates.download', ['template' => $this->id] + $request->only(['scope_type', 'company_id', 'site_id']), false);
            if (is_array($source) && is_string($source['download_filename'] ?? null)) {
                $values['download_filename'] = $source['download_filename'];
            }
        }

        return $values;
    }
}
