<?php

namespace App\Http\Requests;

use App\Authorization\DocumentScope;
use App\Authorization\ManageIncomingCorrespondence;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class IncomingCorrespondenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $method = $this->route()->getActionMethod();
        $allowsAllDepartments = in_array($method, ['index', 'export'], true);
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
            app(ManageIncomingCorrespondence::class)->authorizedListingContexts($this->user(), $this->integer('company_id'), $this->integer('site_id'), null, true);

            return true;
        }

        $permission = match ($method) {
            'store', 'update' => 'incoming.drafts.manage', 'register' => 'incoming.register',
            'operate', 'options' => 'incoming.operations.manage', default => null,
        };
        app(ManageIncomingCorrespondence::class)->authorizeContext($this->user(), $this->documentScope(), $permission);

        return true;
    }

    public function documentScope(): DocumentScope
    {
        return new DocumentScope($this->integer('company_id'), $this->integer('site_id'), $this->filled('department_id') ? $this->integer('department_id') : null);
    }

    public function messages(): array
    {
        return array_fill_keys(['required', 'integer', 'min', 'max', 'prohibited', 'boolean'], 'incomingValidation');
    }

    public function rules(): array
    {
        $method = $this->route()->getActionMethod();
        $allowsAllDepartments = in_array($method, ['index', 'export'], true);
        $rules = ['company_id' => ['required', 'integer'], 'site_id' => ['required', 'integer'], 'department_id' => ['nullable', 'integer'],
            'all_departments' => $allowsAllDepartments ? ['sometimes', 'boolean'] : ['prohibited'],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'format' => ['sometimes', Rule::in(['xlsx', 'pdf'])],
            'search' => ['sometimes', 'nullable', 'string', 'max:200'],
            'type_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'language' => ['sometimes', Rule::in(['en', 'lo'])],
            'filter_status' => ['sometimes', 'nullable', Rule::in(['draft', 'received', 'assigned', 'in_progress', 'responded', 'closed'])],
            'filter_channel' => ['sometimes', 'nullable', Rule::in(['email', 'courier', 'hand_delivery', 'post', 'other'])],
            'filter_due' => ['sometimes', 'nullable', Rule::in(['overdue', 'today'])],
            'filter_response' => ['sometimes', 'nullable', Rule::in(['pending', 'completed'])]];
        if ($allowsAllDepartments && $this->boolean('all_departments')) {
            $rules['department_id'] = ['prohibited'];
        }
        if ($method === 'register') {
            foreach (array_diff(array_keys($this->all()), ['company_id', 'site_id', 'department_id', 'page', 'per_page']) as $field) {
                $rules[$field] = ['prohibited'];
            }
        }

        return $rules;
    }
}
