<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDepartmentServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $departmentService = $this->route('department_service');

        return [
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('hospital_id', $this->user()?->hospital_id)],
            'name' => ['required', 'string', 'max:150', Rule::unique('department_services', 'name')
                ->where('department_id', $this->input('department_id'))->ignore($departmentService?->id)],
            'category' => ['required', Rule::in(['consultation', 'diagnostic', 'procedure', 'therapy', 'supply', 'other'])],
            'description' => ['nullable', 'string', 'max:500'],
            'price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['is_active' => $this->boolean('is_active')]);
    }
}
