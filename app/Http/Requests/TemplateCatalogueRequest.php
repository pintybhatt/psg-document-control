<?php

namespace App\Http\Requests;

use App\Authorization\TemplateCatalogue;

class TemplateCatalogueRequest extends RbacScopeRequest
{
    public function rules(): array
    {
        if ($this->isMethod('GET')) {
            return parent::rules() + [
                'status' => ['nullable', 'string', 'in:current,published,superseded,inactive,retired'],
                'q' => ['nullable', 'string', 'max:200'],
            ];
        }

        $method = $this->route()?->getActionMethod();

        if ($this->isMethod('PATCH')) {
            return parent::rules() + TemplateCatalogue::updateRules();
        }

        if ($this->isMethod('POST')) {
            return parent::rules() + match ($method) {
                'retire', 'publish' => ['reason' => ['required', 'string', 'max:2000']],
                'createReplacement' => TemplateCatalogue::replacementRules(),
                default => TemplateCatalogue::creationRules(),
            };
        }

        return parent::rules();
    }

    /** @return array<string, mixed> */
    public function catalogueData(): array
    {
        return $this->except(['scope_type', 'company_id', 'site_id', 'q', 'page', 'per_page', 'file', '_method']);
    }
}
