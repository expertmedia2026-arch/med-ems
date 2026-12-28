<?php

namespace App\Http\Requests;

use App\Models\HospitalSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePrescriptionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ((HospitalSetting::current()->prescription_fulfillment_mode ?? 'in_house') === 'in_house') {
            $this->merge([
                'requires_in_facility_administration' => $this->boolean('requires_in_facility_administration'),
            ]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $external = (HospitalSetting::current()->prescription_fulfillment_mode ?? 'in_house') === 'external';

        return [
            'drug_id' => $external ? ['nullable', 'prohibited'] : ['required', Rule::exists('drugs', 'id')->where('is_active', true)],
            'medication_name' => $external ? ['required', 'string', 'max:150'] : ['prohibited'],
            'dosage' => ['required', 'string', 'max:100'],
            'frequency' => ['required', 'string', 'max:100'],
            'duration' => ['required', 'string', 'max:100'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'instructions' => ['nullable', 'string', 'max:255'],
            'requires_in_facility_administration' => $external ? ['prohibited'] : ['boolean'],
            'required_administration_count' => ['nullable', 'required_if:requires_in_facility_administration,1', 'integer', 'min:1', 'max:100'],
        ];
    }
}
