<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BookSurgeryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'procedure_name' => ['required', 'string', 'max:200'],
            'eye' => ['nullable', Rule::in(['right', 'left', 'both'])],
            'scheduled_at' => ['required', 'date', 'after:now'],
            'surgeon_id' => ['required', Rule::exists('users', 'id')->where('hospital_id', $this->user()?->hospital_id)->where('role', 'doctor')->where('is_active', true)],
        ];
    }
}
