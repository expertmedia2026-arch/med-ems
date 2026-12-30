<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PatientSyncChangeLogService
{
    /**
     * Record patient changes for offline-enabled hospitals on the central server.
     */
    public function record(Patient $patient, string $operation): void
    {
        if (config('offline.is_local_server') || ! $patient->hospital_id) {
            return;
        }

        $hospitalIsOfflineEnabled = DB::table('hospitals')
            ->where('id', $patient->hospital_id)
            ->where('offline_enabled', true)
            ->exists();

        if (! $hospitalIsOfflineEnabled) {
            return;
        }

        $payload = $operation === 'deleted'
            ? null
            : PatientSyncOutboxService::patientPayload($patient->getAttributes());

        DB::table('sync_change_log')->insert([
            'event_id' => (string) Str::uuid(),
            'hospital_id' => $patient->hospital_id,
            'record_type' => 'patient',
            'record_id' => $patient->getKey(),
            'operation' => $operation,
            'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
