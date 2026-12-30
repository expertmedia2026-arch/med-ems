<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class PatientSyncPuller
{
    public function __construct(
        private readonly PatientSyncReceiver $receiver,
        private readonly HospitalRecordSyncService $records,
    ) {}

    /** @return array{applied: int, deleted: int, conflicts: int, remaining: bool, configured: bool} */
    public function pull(int $limit = 100): array
    {
        $hospitalId = (string) config('offline.hospital_id');
        $baseUrl = trim((string) config('offline.server_url'));
        $token = trim((string) config('offline.sync_token'));

        if (! config('offline.is_local_server') || $hospitalId === '' || $baseUrl === '' || $token === '') {
            return ['applied' => 0, 'deleted' => 0, 'conflicts' => 0, 'remaining' => false, 'configured' => false];
        }

        $cursor = (int) (DB::table('patient_sync_pull_cursors')->where('hospital_id', $hospitalId)->value('last_change_id') ?? 0);
        $applied = 0;
        $deleted = 0;
        $conflicts = 0;
        $processed = 0;
        $hasMore = false;

        while ($processed < $limit) {
            $pageLimit = min(100, $limit - $processed);

            try {
                $response = Http::acceptJson()
                    ->withToken($token)
                    ->timeout((int) config('offline.sync_timeout', 15))
                    ->get(rtrim($baseUrl, '/').'/api/sync/changes', ['after' => $cursor, 'limit' => $pageLimit]);

                if (! $response->successful()) {
                    throw new RuntimeException('HTTP '.$response->status().': '.(string) ($response->json('message') ?? $response->body()));
                }

                $changes = $response->json('data.changes');
                if (! is_array($changes)) {
                    throw new RuntimeException('The central server returned an invalid patient change page.');
                }

                $hasMore = (bool) $response->json('data.has_more', false);
            } catch (Throwable $exception) {
                DB::table('patient_sync_pull_cursors')->updateOrInsert(
                    ['hospital_id' => $hospitalId],
                    ['last_error' => Str::limit($exception->getMessage(), 1000, ''), 'updated_at' => now()],
                );

                throw $exception;
            }

            if ($changes === []) {
                $hasMore = false;
                break;
            }

            foreach ($changes as $change) {
                if (! is_array($change)) {
                    throw new RuntimeException('The central server returned an invalid patient change item.');
                }

                try {
                    $result = $this->applyChange($hospitalId, $change);
                } catch (Throwable $exception) {
                    DB::table('patient_sync_pull_cursors')->updateOrInsert(
                        ['hospital_id' => $hospitalId],
                        ['last_error' => Str::limit($exception->getMessage(), 1000, ''), 'updated_at' => now()],
                    );

                    throw $exception;
                }
                $cursor = (int) $change['change_id'];
                $processed++;
                $applied += $result === 'applied' ? 1 : 0;
                $deleted += $result === 'deleted' ? 1 : 0;
                $conflicts += $result === 'conflict' ? 1 : 0;
            }

            DB::table('patient_sync_pull_cursors')->updateOrInsert(
                ['hospital_id' => $hospitalId],
                ['last_change_id' => $cursor, 'last_error' => null, 'updated_at' => now()],
            );

            if (! $hasMore) {
                break;
            }
        }

        return [
            'applied' => $applied,
            'deleted' => $deleted,
            'conflicts' => $conflicts,
            'remaining' => $hasMore,
            'configured' => true,
        ];
    }

    /** @param array<string, mixed> $change @return 'applied'|'deleted'|'conflict' */
    private function applyChange(string $hospitalId, array $change): string
    {
        if (($change['record_type'] ?? null) !== 'patient') {
            $changeId = filter_var($change['change_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $eventId = $change['event_id'] ?? null;
            $recordId = $change['record_id'] ?? null;
            if ($changeId === false || ! is_string($eventId) || ! Str::isUuid($eventId)
                || ! is_string($recordId) || ! $this->isValidRecordId($recordId)
                || ! $this->records->isSyncable((string) ($change['record_type'] ?? ''))
                || ! in_array($change['operation'] ?? null, ['upsert', 'deleted'], true)) {
                throw new RuntimeException('The central server returned an unsupported hospital record change.');
            }
            $generic = (object) $change;
            $result = $this->records->receiveCentralChange($hospitalId, $generic);
            if ($result === 'conflict') {
                return 'conflict';
            }

            return ($change['operation'] ?? null) === 'deleted' ? 'deleted' : 'applied';
        }

        $changeId = filter_var($change['change_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $eventId = $change['event_id'] ?? null;
        $patientId = $change['record_id'] ?? null;
        $operation = $change['operation'] ?? null;
        $payload = $change['payload'] ?? null;

        if ($changeId === false || ! is_string($eventId) || ! Str::isUuid($eventId)
            || ! is_string($patientId) || ! $this->isValidRecordId($patientId)
            || ($change['record_type'] ?? null) !== 'patient' || ! in_array($operation, ['upsert', 'deleted'], true)) {
            throw new RuntimeException('The central server returned an unsupported patient change.');
        }

        if ($operation === 'upsert'
            && (! is_array($payload)
                || array_diff(array_keys($payload), PatientSyncOutboxService::PATIENT_COLUMNS) !== []
                || (string) ($payload['id'] ?? '') !== $patientId)) {
            throw new RuntimeException('The central server returned an invalid patient payload.');
        }

        return DB::transaction(function () use ($hospitalId, $changeId, $eventId, $patientId, $operation, $payload): string {
            $existing = DB::table('patients')->where('id', $patientId)->where('hospital_id', $hospitalId)->first();
            $state = DB::table('patient_sync_states')
                ->where('hospital_id', $hospitalId)
                ->where('patient_id', $patientId)
                ->first();
            $conflictMessage = null;

            if ($existing && (! $state || ! $this->receiver->snapshotsMatch($existing, $state->payload))) {
                $conflictMessage = 'The local patient record changed since its last confirmed sync. Review both copies before resolving this item.';
            }

            if ($operation === 'deleted' && $existing && ! $conflictMessage) {
                DB::table('patients')->where('id', $patientId)->where('hospital_id', $hospitalId)->delete();
                DB::table('patient_sync_states')->where('hospital_id', $hospitalId)->where('patient_id', $patientId)->delete();
            } elseif ($operation === 'upsert' && ! $conflictMessage) {
                try {
                    $this->receiver->assertUniquePatientValues($hospitalId, $patientId, $payload);
                } catch (ConflictHttpException $exception) {
                    $conflictMessage = $exception->getMessage();
                }

                if (! $conflictMessage) {
                    $patient = $payload;
                    unset($patient['id']);

                    if ($existing) {
                        DB::table('patients')->where('id', $patientId)->where('hospital_id', $hospitalId)->update($patient + ['updated_at' => now()]);
                    } else {
                        DB::table('patients')->insert($patient + [
                            'id' => $patientId,
                            'hospital_id' => $hospitalId,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $stateId = $state->id ?? (string) Str::uuid();
                    DB::table('patient_sync_states')->updateOrInsert(
                        ['hospital_id' => $hospitalId, 'patient_id' => $patientId],
                        [
                            'id' => $stateId,
                            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                            'created_at' => $state->created_at ?? now(),
                            'updated_at' => now(),
                        ],
                    );
                }
            }

            if ($conflictMessage) {
                DB::table('patient_sync_conflicts')->updateOrInsert(
                    ['hospital_id' => $hospitalId, 'change_id' => $changeId],
                    [
                        'id' => (string) (DB::table('patient_sync_conflicts')->where('hospital_id', $hospitalId)->where('change_id', $changeId)->value('id') ?? Str::uuid()),
                        'event_id' => $eventId,
                        'patient_id' => $patientId,
                        'operation' => $operation,
                        'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
                        'message' => $conflictMessage,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );

                return 'conflict';
            }

            return $operation === 'deleted' ? 'deleted' : 'applied';
        }, 3);
    }

    /** @return Collection<int, object> */
    public function unresolvedConflicts(string $hospitalId): Collection
    {
        return DB::table('patient_sync_conflicts')
            ->where('hospital_id', $hospitalId)
            ->whereNull('resolved_at')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['id', 'change_id', 'patient_id', 'operation', 'message', 'created_at']);
    }

    public function markConflictReviewed(string $hospitalId, string $conflictId): bool
    {
        return DB::table('patient_sync_conflicts')
            ->where('id', $conflictId)
            ->where('hospital_id', $hospitalId)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'updated_at' => now()]) === 1;
    }

    private function isValidRecordId(string $id): bool
    {
        return DB::getDriverName() === 'pgsql' ? Str::isUuid($id) : ctype_digit($id);
    }
}
