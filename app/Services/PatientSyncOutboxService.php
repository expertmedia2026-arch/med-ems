<?php

namespace App\Services;

use App\Models\Patient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class PatientSyncOutboxService
{
    /** @var list<string> */
    public const PATIENT_COLUMNS = [
        'id', 'hospital_number', 'first_name', 'last_name', 'gender', 'date_of_birth', 'dob_estimated',
        'phone', 'email', 'address', 'blood_group', 'genotype', 'allergies', 'next_of_kin_name',
        'next_of_kin_phone', 'is_nhis', 'nhis_number', 'registration_paid_at', 'identity_status', 'photo_path',
    ];

    public function record(Patient $patient): void
    {
        $hospitalId = config('offline.hospital_id');

        if (! config('offline.is_local_server') || ! $hospitalId || (string) $patient->hospital_id !== (string) $hospitalId) {
            return;
        }

        $payload = self::patientPayload($patient->getAttributes());
        $files = [];
        $photoPath = $payload['photo_path'] ?? null;
        if (is_string($photoPath) && $photoPath !== '') {
            if (! str_starts_with($photoPath, 'patient-photos/') || str_contains($photoPath, '..') || str_starts_with($photoPath, '/') || str_contains($photoPath, '\\')) {
                throw new RuntimeException('The patient photo path is invalid for synchronization.');
            }

            $storage = Storage::disk('local');
            if (! $storage->exists($photoPath)) {
                throw new RuntimeException('The patient photo is missing from local storage and cannot be queued for synchronization.');
            }

            $contents = $storage->get($photoPath);
            if (strlen($contents) > 20 * 1024 * 1024) {
                throw new RuntimeException('The patient photo exceeds the 20 MB sync transfer limit.');
            }

            $files['photo_path'] = base64_encode($contents);
        }
        $basePayload = DB::table('patient_sync_states')
            ->where('hospital_id', $hospitalId)
            ->where('patient_id', $patient->getKey())
            ->value('payload');

        $prior = DB::table('patient_sync_outbox')
            ->where('hospital_id', $hospitalId)
            ->where('patient_id', $patient->getKey())
            ->where('status', 'pending')
            ->where('attempts', 0)
            ->orderByDesc('created_at')
            ->first();

        if ($prior) {
            DB::table('patient_sync_outbox')->where('id', $prior->id)->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'files' => $files === [] ? null : json_encode($files, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

            return;
        }

        DB::table('patient_sync_outbox')->insert([
            'id' => (string) Str::uuid(),
            'hospital_id' => $hospitalId,
            'patient_id' => $patient->getKey(),
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'files' => $files === [] ? null : json_encode($files, JSON_THROW_ON_ERROR),
            'base_payload' => $basePayload,
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function claimNext(string $hospitalId): ?object
    {
        return DB::transaction(function () use ($hospitalId): ?object {
            DB::table('patient_sync_outbox')
                ->where('hospital_id', $hospitalId)
                ->where('status', 'processing')
                ->where('locked_until', '<=', now())
                ->update([
                    'status' => 'failed',
                    'locked_until' => null,
                    'last_error' => 'The sender stopped before confirming the previous attempt; it will be retried.',
                    'next_attempt_at' => now(),
                    'updated_at' => now(),
                ]);

            $outbox = DB::table('patient_sync_outbox as outbox')
                ->where('outbox.hospital_id', $hospitalId)
                ->whereIn('outbox.status', ['pending', 'failed'])
                ->where(function ($query): void {
                    $query->whereNull('outbox.next_attempt_at')->orWhere('outbox.next_attempt_at', '<=', now());
                })
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('patient_sync_outbox as previous')
                        ->whereColumn('previous.hospital_id', 'outbox.hospital_id')
                        ->whereColumn('previous.patient_id', 'outbox.patient_id')
                        ->where('previous.status', '!=', 'sent')
                        ->where(function ($earlier): void {
                            $earlier->whereColumn('previous.created_at', '<', 'outbox.created_at')
                                ->orWhere(function ($sameTime): void {
                                    $sameTime->whereColumn('previous.created_at', '=', 'outbox.created_at')
                                        ->whereColumn('previous.id', '<', 'outbox.id');
                                });
                        });
                })
                ->orderBy('outbox.created_at')
                ->orderBy('outbox.id')
                ->lockForUpdate()
                ->first();

            if (! $outbox) {
                return null;
            }

            DB::table('patient_sync_outbox')->where('id', $outbox->id)->update([
                'status' => 'processing',
                'locked_until' => now()->addMinutes(2),
                'updated_at' => now(),
            ]);

            return DB::table('patient_sync_outbox')->where('id', $outbox->id)->first();
        });
    }

    public function markSent(string $outboxId): void
    {
        DB::transaction(function () use ($outboxId): void {
            $outbox = DB::table('patient_sync_outbox')->where('id', $outboxId)->where('status', 'processing')->first();
            if (! $outbox) {
                return;
            }

            $payload = is_array($outbox->payload)
                ? $outbox->payload
                : json_decode((string) $outbox->payload, true, flags: JSON_THROW_ON_ERROR);
            $state = DB::table('patient_sync_states')
                ->where('hospital_id', $outbox->hospital_id)
                ->where('patient_id', $outbox->patient_id)
                ->first();

            DB::table('patient_sync_states')->updateOrInsert(
                ['hospital_id' => $outbox->hospital_id, 'patient_id' => $outbox->patient_id],
                [
                    'id' => $state->id ?? (string) Str::uuid(),
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'created_at' => $state->created_at ?? now(),
                    'updated_at' => now(),
                ],
            );

            DB::table('patient_sync_outbox')->where('id', $outboxId)->update([
                'status' => 'sent',
                'synced_at' => now(),
                'locked_until' => null,
                'last_error' => null,
                'updated_at' => now(),
            ]);
        });
    }

    public function markFailed(string $outboxId, string $error): void
    {
        $outbox = DB::table('patient_sync_outbox')->where('id', $outboxId)->first();

        if (! $outbox) {
            throw new RuntimeException('The claimed patient sync item disappeared.');
        }

        $attempts = (int) $outbox->attempts + 1;
        $delayMinutes = min(60, 2 ** min($attempts, 6));

        DB::table('patient_sync_outbox')->where('id', $outboxId)->update([
            'status' => 'failed',
            'attempts' => $attempts,
            'last_error' => Str::limit($error, 1000, ''),
            'next_attempt_at' => now()->addMinutes($delayMinutes),
            'locked_until' => null,
            'updated_at' => now(),
        ]);
    }

    /** @return array{pending: int, failed: int, processing: int, sent: int} */
    public function counts(string $hospitalId): array
    {
        $counts = DB::table('patient_sync_outbox')
            ->where('hospital_id', $hospitalId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'processing' => (int) ($counts['processing'] ?? 0),
            'sent' => (int) ($counts['sent'] ?? 0),
        ];
    }

    /** @return Collection<int, object> */
    public function unresolved(string $hospitalId): Collection
    {
        return DB::table('patient_sync_outbox')
            ->where('hospital_id', $hospitalId)
            ->where('status', '!=', 'sent')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'patient_id', 'status', 'attempts', 'last_error', 'next_attempt_at', 'created_at']);
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> */
    public static function patientPayload(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(self::PATIENT_COLUMNS));
    }
}
