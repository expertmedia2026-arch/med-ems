<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveEyeClinicRecordRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['glasses_prescribed' => $this->boolean('glasses_prescribed')]);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'presenting_complaint' => ['nullable', 'string', 'max:5000'],
            'visual_acuity_right' => ['nullable', 'string', 'max:40'],
            'visual_acuity_left' => ['nullable', 'string', 'max:40'],
            'intraocular_pressure_right' => ['nullable', 'string', 'max:40'],
            'intraocular_pressure_left' => ['nullable', 'string', 'max:40'],
            'diagnosis' => ['nullable', 'string', 'max:5000'],
            'clinical_notes' => ['nullable', 'string', 'max:10000'],
            'glasses_prescribed' => ['boolean'],
            'right_sphere' => ['nullable', 'string', 'max:20'],
            'right_cylinder' => ['nullable', 'string', 'max:20'],
            'right_axis' => ['nullable', 'string', 'max:20'],
            'left_sphere' => ['nullable', 'string', 'max:20'],
            'left_cylinder' => ['nullable', 'string', 'max:20'],
            'left_axis' => ['nullable', 'string', 'max:20'],
            'near_addition' => ['nullable', 'string', 'max:20'],
            'glasses_status' => ['required', Rule::in(['not_required', 'prescribed', 'ready', 'collected'])],
            'glasses_collected_at' => ['nullable', 'date', 'required_if:glasses_status,collected'],
            'glasses_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
