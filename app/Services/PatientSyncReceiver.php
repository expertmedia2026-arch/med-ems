<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PatientSyncReceiver
{
    /** @param array<string, mixed> $patient @return array{created: bool, duplicate: bool} */
    public function receive(string $eventId, string|int $hospitalId, array $patient, ?array $baseSnapshot = null, array $files = []): array
    {
        return DB::transaction(function () use ($eventId, $hospitalId, $patient, $baseSnapshot, $files): array {
            $patientId = $patient['id'];
            $receipt = DB::table('patient_sync_receipts')->where('id', $eventId)->first();

            if ($receipt) {
                if ((string) $receipt->hospital_id !== (string) $hospitalId || (string) $receipt->patient_id !== (string) $patientId) {
                    throw new ConflictHttpException('This sync event ID has already been used for another patient.');
                }

                return ['created' => false, 'duplicate' => true];
            }

            $existing = DB::table('patients')->where('id', $patientId)->first();
            if ($existing && (string) $existing->hospital_id !== (string) $hospitalId) {
                throw new ConflictHttpException('The patient ID belongs to another hospital.');
            }

            $state = DB::table('patient_sync_states')
                ->where('hospital_id', $hospitalId)
                ->where('patient_id', $patientId)
                ->first();

            if ($existing && ! $state) {
                throw new ConflictHttpException('This patient exists on the central server without a sync baseline. Review the record before syncing changes.');
            }

            if ($baseSnapshot !== null && (string) ($baseSnapshot['id'] ?? '') !== (string) $patientId) {
                throw new ConflictHttpException('The patient sync baseline does not match the patient ID.');
            }

            $expectedSnapshot = $baseSnapshot ?? $state?->payload;

            if ($existing && ($expectedSnapshot === null || ! $this->snapshotsMatch($existing, $expectedSnapshot))) {
                throw new ConflictHttpException('The central patient record changed since its last sync. Review the conflict before retrying.');
            }

            $this->assertUniquePatientValues($hospitalId, $patientId, $patient);
            $this->writePhoto($patient, $files, $existing ? (array) $existing : []);
            $snapshot = $patient;
            unset($patient['id']);

            if ($existing) {
                DB::table('patients')->where('id', $patientId)->where('hospital_id', $hospitalId)->update($patient + [
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('patients')->insert($patient + [
                    'id' => $patientId,
                    'hospital_id' => $hospitalId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('patient_sync_states')->updateOrInsert(
                ['hospital_id' => $hospitalId, 'patient_id' => $patientId],
                [
                    'id' => $state->id ?? (string) Str::uuid(),
                    'payload' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                    'created_at' => $state->created_at ?? now(),
                ],
            );

            DB::table('patient_sync_receipts')->insert([
                'id' => $eventId,
                'hospital_id' => $hospitalId,
                'patient_id' => $patientId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['created' => ! $existing, 'duplicate' => false];
        }, 3);
    }

    /** @param array<string, mixed> $patient @param array<string, string> $files @param array<string, mixed> $existing */
    private function writePhoto(array $patient, array $files, array $existing): void
    {
        $path = $patient['photo_path'] ?? null;
        $pathWasProvided = array_key_exists('photo_path', $patient);
        if ($path !== null && (! is_string($path) || ! str_starts_with($path, 'patient-photos/') || $path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\'))) {
            throw new ConflictHttpException('The synchronized patient photo path is invalid.');
        }

        if (isset($files['photo_path'])) {
            $contents = base64_decode($files['photo_path'], true);
            if ($contents === false || strlen($contents) > 20 * 1024 * 1024 || ! is_string($path) || $path === '') {
                throw new ConflictHttpException('The synchronized patient photo data is invalid.');
            }

            Storage::disk('local')->put($path, $contents);
        } elseif ($path !== null && ! Storage::disk('local')->exists($path)) {
            throw new ConflictHttpException('The patient photo file is missing from the sync request.');
        }

        $oldPath = $existing['photo_path'] ?? null;
        if ($pathWasProvided && is_string($oldPath) && $oldPath !== '' && $oldPath !== $path) {
            Storage::disk('local')->delete($oldPath);
        }
    }

    /** @param array<string, mixed>|string $storedSnapshot */
    public function snapshotsMatch(object $existing, array|string $storedSnapshot): bool
    {
        $snapshot = is_array($storedSnapshot)
            ? $storedSnapshot
            : json_decode($storedSnapshot, true, flags: JSON_THROW_ON_ERROR);
        $columns = array_keys($snapshot);

        return $this->normalizeSnapshot((array) $existing, $columns)
            === $this->normalizeSnapshot($snapshot, $columns);
    }

    /** @param array<string, mixed> $snapshot @param list<string> $columns @return array<string, mixed> */
    private function normalizeSnapshot(array $snapshot, array $columns): array
    {
        $normalized = [];

        foreach ($columns as $column) {
            $value = $snapshot[$column] ?? null;
            if (in_array($column, ['dob_estimated', 'is_nhis'], true)) {
                $value = $value === null ? null : (bool) $value;
            } elseif ($column === 'date_of_birth' && $value !== null) {
                $value = substr((string) $value, 0, 10);
            } elseif ($column === 'registration_paid_at' && $value !== null) {
                $value = date('Y-m-d H:i:s', strtotime((string) $value));
            } elseif ($value !== null) {
                $value = (string) $value;
            }

            $normalized[$column] = $value;
        }

        return $normalized;
    }

    /** @param array<string, mixed> $patient */
    public function assertUniquePatientValues(string|int $hospitalId, string|int $patientId, array $patient): void
    {
        foreach (['hospital_number', 'phone', 'email'] as $column) {
            $value = $patient[$column] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            $conflict = DB::table('patients')
                ->where('hospital_id', $hospitalId)
                ->where($column, $value)
                ->where('id', '!=', $patientId)
                ->exists();

            if ($conflict) {
                throw new ConflictHttpException("Another patient in this hospital already uses this {$column}.");
            }
        }
    }
}
