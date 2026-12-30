<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SyncPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>|string> */
    public function rules(): array
    {
        $idRule = DB::getDriverName() === 'pgsql' ? 'uuid' : 'integer';

        return [
            'event_id' => ['required', 'uuid'],
            'patient' => ['required', 'array:id,hospital_number,first_name,last_name,gender,date_of_birth,dob_estimated,phone,email,address,blood_group,genotype,allergies,next_of_kin_name,next_of_kin_phone,is_nhis,nhis_number,registration_paid_at,identity_status,photo_path'],
            'files' => ['nullable', 'array:photo_path'],
            'files.photo_path' => ['nullable', 'string', 'max:28000000'],
            'patient.id' => ['required', $idRule],
            'patient.hospital_number' => ['required', 'string', 'max:100'],
            'patient.first_name' => ['required', 'string', 'max:100'],
            'patient.last_name' => ['required', 'string', 'max:100'],
            'patient.gender' => ['required', Rule::in(['male', 'female'])],
            'patient.date_of_birth' => ['required', 'date'],
            'patient.dob_estimated' => ['nullable', 'boolean'],
            'patient.phone' => ['nullable', 'string', 'max:20'],
            'patient.email' => ['nullable', 'email', 'max:255'],
            'patient.address' => ['nullable', 'string', 'max:500'],
            'patient.blood_group' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'patient.genotype' => ['nullable', Rule::in(['AA', 'AS', 'SS', 'AC', 'SC'])],
            'patient.allergies' => ['nullable', 'string', 'max:5000'],
            'patient.next_of_kin_name' => ['nullable', 'string', 'max:150'],
            'patient.next_of_kin_phone' => ['nullable', 'string', 'max:20'],
            'patient.is_nhis' => ['nullable', 'boolean'],
            'patient.nhis_number' => ['nullable', 'string', 'max:50'],
            'patient.registration_paid_at' => ['nullable', 'date'],
            'patient.identity_status' => ['nullable', Rule::in(['identified', 'unidentified', 'external_mortuary'])],
            'patient.photo_path' => ['nullable', 'string', 'max:255'],
            'base_snapshot' => ['nullable', 'array:id,hospital_number,first_name,last_name,gender,date_of_birth,dob_estimated,phone,email,address,blood_group,genotype,allergies,next_of_kin_name,next_of_kin_phone,is_nhis,nhis_number,registration_paid_at,identity_status,photo_path'],
            'base_snapshot.id' => ['required_with:base_snapshot', $idRule],
        ];
    }
}
