<?php

namespace App\Http\Requests\Api;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncRecordRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'event_id' => ['required', 'uuid'],
            'record_type' => ['required', 'string', Rule::in(array_keys(config('offline_sync.records', [])))],
            'operation' => ['required', Rule::in(['upsert', 'deleted'])],
            'record' => ['nullable', 'array'],
            'base_snapshot' => ['nullable', 'array'],
            'files' => ['nullable', 'array'],
            'files.*' => ['required', 'string', 'max:27962028'],
        ];
    }
}
