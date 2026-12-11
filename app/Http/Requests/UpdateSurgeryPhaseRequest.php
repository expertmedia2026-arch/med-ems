<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSurgeryPhaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'phase' => ['required', Rule::in(['preoperative', 'start', 'complete', 'cancel'])],
            'preoperative_assessment' => ['nullable', 'string', 'max:10000', 'required_if:phase,preoperative'],
            'operation_notes' => ['nullable', 'string', 'max:10000', 'required_if:phase,complete'],
            'postoperative_notes' => ['nullable', 'string', 'max:10000', 'required_if:phase,complete'],
            'follow_up_date' => ['nullable', 'date', 'after_or_equal:today'],
            'cancellation_reason' => ['nullable', 'string', 'max:1000', 'required_if:phase,cancel'],
        ];
    }
}
