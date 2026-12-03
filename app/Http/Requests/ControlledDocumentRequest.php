<?php

namespace App\Http\Requests;

use App\Authorization\DocumentScope;
use App\Authorization\ManageControlledDocuments;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ControlledDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $method = $this->route()->getActionMethod();
        $allowsAllDepartments = $method === 'index';
        $scopeRules = [
            'company_id' => ['required', 'integer', 'min:1'],
            'site_id' => ['required', 'integer', 'min:1'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'all_departments' => $allowsAllDepartments ? ['sometimes', 'boolean'] : ['prohibited'],
        ];
        if ($allowsAllDepartments && $this->boolean('all_departments')) {
            $scopeRules['department_id'] = ['prohibited'];
        }
        Validator::make($this->only(['company_id', 'site_id', 'department_id', 'all_departments']), $scopeRules, $this->messages())->validate();

        if ($allowsAllDepartments && $this->boolean('all_departments')) {
            app(ManageControlledDocuments::class)->authorizedListingContexts($this->user(), $this->integer('company_id'), $this->integer('site_id'), null, true);

            return true;
        }

        $permission = match ($method) {
            'recordReview', 'adjustReviewDate' => 'controlled.reviews.record',
            'recordApproval' => $this->input('decision') === 'submitted' ? 'controlled.drafts.manage' : 'controlled.approvals.record',
            'store', 'update', 'revise' => 'controlled.drafts.manage', 'register' => 'controlled.register', 'release' => 'controlled.release', 'changeStatus' => 'controlled.status.manage', default => null,
        };
        app(ManageControlledDocuments::class)->authorizeContext($this->user(), $this->documentScope(), $permission);

        return true;
    }

    public function documentScope(): DocumentScope
    {
        return new DocumentScope($this->integer('company_id'), $this->integer('site_id'), $this->filled('department_id') ? $this->integer('department_id') : null);
    }

    public function messages(): array
    {
        return array_fill_keys(['required', 'integer', 'min', 'max', 'string', 'in', 'boolean', 'prohibited'], 'controlledValidation');
    }

    public function rules(): array
    {
        $allowsAllDepartments = $this->route()->getActionMethod() === 'index';
        $rules = ['company_id' => ['required', 'integer'], 'site_id' => ['required', 'integer'], 'department_id' => ['nullable', 'integer'],
            'all_departments' => $allowsAllDepartments ? ['sometimes', 'boolean'] : ['prohibited']];
        if ($allowsAllDepartments && $this->boolean('all_departments')) {
            $rules['department_id'] = ['prohibited'];
        }
        if ($allowsAllDepartments) {
            $rules['language'] = ['sometimes', Rule::in(['en', 'lo'])];
        }
        if ($this->isMethod('GET')) {
            $rules += ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
                'search' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', Rule::in(['draft', 'current', 'superseded', 'obsolete', 'archived'])], 'type_id' => ['nullable', 'integer']];
        }

        return $rules;
    }

    /** @return array<string, mixed> */
    public function documentData(): array
    {
        return $this->except(['company_id', 'site_id', 'department_id']);
    }
}
