<?php

namespace App\Services;

use App\Enums\VisitStatus;
use App\Models\Patient;
use App\Models\Visit;
use App\Notifications\HospitalActionNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class HospitalRecordSyncService
{
    /** @return array<string, list<string>> */
    public function records(): array
    {
        return config('offline_sync.records', []);
    }

    public function isSyncable(string $table): bool
    {
        return isset($this->records()[$table]);
    }

    public function record(Model $model, string $operation): void
    {
        $this->recordAttributes($model->getTable(), $model->getAttributes(), (string) $model->getAttribute('hospital_id'), $operation);
    }

    /** @param array<string, mixed> $attributes */
    public function recordAttributes(string $table, array $attributes, string $hospitalId, string $operation): void
    {
        if (! $this->isSyncable($table) || $hospitalId === '') {
            return;
        }

        $recordId = (string) ($attributes['id'] ?? '');
        if ($recordId === '') {
            return;
        }
        $payload = $operation === 'deleted' ? null : $this->snapshot($table, $attributes);
        $files = $payload === null ? [] : $this->captureFiles($table, $payload);

        if (config('offline.is_local_server')) {
            if ((string) config('offline.hospital_id') !== $hospitalId) {
                return;
            }

            $prior = DB::table('hospital_sync_outbox')
                ->where('hospital_id', $hospitalId)
                ->where('record_type', $table)
                ->where('record_id', $recordId)
                ->where('status', '!=', 'sent')
                ->orderByDesc('queue_order')
                ->first();
            $basePayload = DB::table('hospital_sync_states')
                ->where('hospital_id', $hospitalId)
                ->where('record_type', $table)
                ->where('record_id', $recordId)
                ->value('payload');
            if ($prior && $prior->status === 'pending' && (int) $prior->attempts === 0) {
                $basePayload = $prior->base_payload ?? $basePayload;
                if ($operation === 'deleted' && $basePayload === null) {
                    $basePayload = json_encode($this->snapshot($table, $attributes), JSON_THROW_ON_ERROR);
                }
                DB::table('hospital_sync_outbox')->where('id', $prior->id)->update([
                    'operation' => $operation,
                    'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
                    'base_payload' => $basePayload,
                    'files' => $files === [] ? null : json_encode($files, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

                return;
            }

            if ($prior && in_array($prior->status, ['pending', 'failed', 'processing'], true)) {
                $basePayload = $prior->operation === 'deleted'
                    ? $prior->base_payload
                    : ($prior->payload ?? $prior->base_payload ?? $basePayload);
            }
            if ($operation === 'deleted' && $basePayload === null) {
                $basePayload = json_encode($this->snapshot($table, $attributes), JSON_THROW_ON_ERROR);
            }

            DB::table('hospital_sync_outbox')->insert([
                'id' => (string) Str::uuid(),
                'hospital_id' => $hospitalId,
                'record_type' => $table,
                'record_id' => $recordId,
                'operation' => $operation,
                'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
                'base_payload' => $basePayload,
                'files' => $files === [] ? null : json_encode($files, JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $offlineEnabled = DB::table('hospitals')->where('id', $hospitalId)->where('offline_enabled', true)->exists();
        if (! $offlineEnabled) {
            return;
        }

        DB::table('sync_change_log')->insert([
            'event_id' => (string) Str::uuid(),
            'hospital_id' => $hospitalId,
            'record_type' => $table,
            'record_id' => $recordId,
            'operation' => $operation,
            'payload' => $payload === null
                ? null
                : json_encode(['record' => $payload, 'files' => $files], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function claimNext(string $hospitalId): ?object
    {
        return DB::transaction(function () use ($hospitalId): ?object {
            DB::table('hospital_sync_outbox')
                ->where('hospital_id', $hospitalId)
                ->where('status', 'processing')
                ->where('locked_until', '<=', now())
                ->update([
                    'status' => 'failed',
                    'locked_until' => null,
                    'last_error' => 'The sender stopped before confirming the previous attempt; it will retry.',
                    'next_attempt_at' => now(),
                    'updated_at' => now(),
                ]);

            $item = DB::table('hospital_sync_outbox')
                ->where('hospital_id', $hospitalId)
                ->whereIn('status', ['pending', 'failed'])
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('hospital_sync_outbox as earlier')
                        ->whereColumn('earlier.hospital_id', 'hospital_sync_outbox.hospital_id')
                        ->whereColumn('earlier.record_type', 'hospital_sync_outbox.record_type')
                        ->whereColumn('earlier.record_id', 'hospital_sync_outbox.record_id')
                        ->whereColumn('earlier.queue_order', '<', 'hospital_sync_outbox.queue_order')
                        ->where('earlier.status', '!=', 'sent');
                })
                ->orderBy('queue_order')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if (! $item) {
                return null;
            }

            DB::table('hospital_sync_outbox')->where('id', $item->id)->update([
                'status' => 'processing',
                'locked_until' => now()->addMinutes(2),
                'updated_at' => now(),
            ]);

            return DB::table('hospital_sync_outbox')->where('id', $item->id)->first();
        });
    }

    public function markSent(string $outboxId): void
    {
        DB::transaction(function () use ($outboxId): void {
            $item = DB::table('hospital_sync_outbox')->where('id', $outboxId)->where('status', 'processing')->first();
            if (! $item) {
                return;
            }

            if ($item->operation === 'deleted') {
                DB::table('hospital_sync_states')->where('hospital_id', $item->hospital_id)
                    ->where('record_type', $item->record_type)->where('record_id', $item->record_id)->delete();
            } else {
                $state = DB::table('hospital_sync_states')->where('hospital_id', $item->hospital_id)
                    ->where('record_type', $item->record_type)->where('record_id', $item->record_id)->first();
                $payload = is_array($item->payload) ? $item->payload : json_decode((string) $item->payload, true, flags: JSON_THROW_ON_ERROR);
                $this->storeState((string) $item->hospital_id, $item->record_type, (string) $item->record_id, $payload, $state);
            }

            DB::table('hospital_sync_outbox')->where('id', $outboxId)->update([
                'status' => 'sent', 'synced_at' => now(), 'locked_until' => null,
                'last_error' => null, 'updated_at' => now(),
            ]);
        });
    }

    public function markFailed(string $outboxId, string $error): void
    {
        $item = DB::table('hospital_sync_outbox')->where('id', $outboxId)->first();
        if (! $item) {
            throw new RuntimeException('The claimed hospital sync item disappeared.');
        }

        $attempts = (int) $item->attempts + 1;
        DB::table('hospital_sync_outbox')->where('id', $outboxId)->update([
            'status' => 'failed',
            'attempts' => $attempts,
            'last_error' => Str::limit($error, 1000, ''),
            'next_attempt_at' => now()->addMinutes(min(60, 2 ** min($attempts, 6))),
            'locked_until' => null,
            'updated_at' => now(),
        ]);
    }

    /** @return array{pending:int,failed:int,processing:int,conflict:int,sent:int} */
    public function counts(string $hospitalId): array
    {
        $counts = DB::table('hospital_sync_outbox')->where('hospital_id', $hospitalId)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'pending' => (int) ($counts['pending'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'processing' => (int) ($counts['processing'] ?? 0),
            'conflict' => (int) ($counts['conflict'] ?? 0),
            'sent' => (int) ($counts['sent'] ?? 0),
        ];
    }

    public function markConflict(string $outboxId, string $error): void
    {
        $item = DB::table('hospital_sync_outbox')->where('id', $outboxId)->where('status', 'processing')->first();
        if (! $item) {
            throw new RuntimeException('The claimed hospital sync item disappeared.');
        }

        DB::table('hospital_sync_outbox')->where('id', $outboxId)->update([
            'status' => 'conflict',
            'attempts' => (int) $item->attempts + 1,
            'last_error' => Str::limit($error, 1000, ''),
            'next_attempt_at' => null,
            'locked_until' => null,
            'updated_at' => now(),
        ]);
    }

    public function parkHttpConflicts(string $hospitalId): int
    {
        return DB::table('hospital_sync_outbox')
            ->where('hospital_id', $hospitalId)
            ->where('status', 'failed')
            ->where('last_error', 'like', 'HTTP 409:%')
            ->update([
                'status' => 'conflict',
                'next_attempt_at' => null,
                'updated_at' => now(),
            ]);
    }

    /** @return Collection<int, object> */
    public function unresolved(string $hospitalId): Collection
    {
        return DB::table('hospital_sync_outbox')->where('hospital_id', $hospitalId)->where('status', '!=', 'sent')
            ->orderByDesc('created_at')->limit(100)
            ->get(['id', 'record_type', 'record_id', 'status', 'attempts', 'last_error', 'next_attempt_at', 'created_at']);
    }

    /** @return Collection<int, object> */
    public function unresolvedConflicts(string $hospitalId): Collection
    {
        return DB::table('hospital_sync_conflicts')->where('hospital_id', $hospitalId)->whereNull('resolved_at')
            ->orderByDesc('created_at')->limit(100)
            ->get(['id', 'change_id', 'record_type', 'record_id', 'operation', 'message', 'created_at']);
    }

    public function markConflictReviewed(string $hospitalId, string $conflictId): bool
    {
        return DB::table('hospital_sync_conflicts')->where('id', $conflictId)->where('hospital_id', $hospitalId)
            ->whereNull('resolved_at')->update(['resolved_at' => now(), 'updated_at' => now()]) === 1;
    }

    public function receiveCentralChange(string $hospitalId, object $change): string
    {
        $packed = is_array($change->payload)
            ? $change->payload
            : json_decode((string) $change->payload, true, flags: JSON_THROW_ON_ERROR);
        $record = $packed['record'] ?? null;
        $files = $packed['files'] ?? [];

        try {
            $result = $this->receive(
                (string) $change->event_id,
                $hospitalId,
                (string) $change->record_type,
                (string) $change->operation,
                is_array($record) ? $record : null,
                null,
                is_array($files) ? $files : [],
            );

            return $result['duplicate'] ? 'duplicate' : ((string) $change->operation === 'deleted' ? 'deleted' : 'applied');
        } catch (ConflictHttpException $exception) {
            $existing = DB::table('hospital_sync_conflicts')->where('hospital_id', $hospitalId)
                ->where('change_id', $change->change_id)->first();

            DB::table('hospital_sync_conflicts')->updateOrInsert(
                ['hospital_id' => $hospitalId, 'change_id' => $change->change_id],
                [
                    'id' => $existing->id ?? (string) Str::uuid(),
                    'event_id' => $change->event_id,
                    'record_type' => $change->record_type,
                    'record_id' => $change->record_id,
                    'operation' => $change->operation,
                    'payload' => $change->payload,
                    'message' => $exception->getMessage(),
                    'created_at' => $existing->created_at ?? now(),
                    'updated_at' => now(),
                ],
            );

            return 'conflict';
        }
    }

    /** @param array<string, mixed> $attributes @return array<string, mixed> */
    public function snapshot(string $table, array $attributes): array
    {
        $allowed = $this->records()[$table] ?? [];
        $snapshot = array_intersect_key($attributes, array_flip($allowed));

        if ($table === 'platform_remittances' && ! empty($snapshot['recorded_by'])) {
            $recorder = DB::table('users')->where('id', $snapshot['recorded_by'])->first(['hospital_id']);
            if (! $recorder || (string) $recorder->hospital_id !== (string) ($attributes['hospital_id'] ?? '')) {
                $snapshot['recorded_by'] = null;
            }
        }

        return $snapshot;
    }

    /** @param array<string, mixed> $row @return array<string, string> */
    public function captureFiles(string $table, array $row): array
    {
        $files = [];

        foreach ((array) config("offline_sync.files.{$table}", []) as $column => $disk) {
            $path = $row[$column] ?? null;
            if (! is_string($path) || $path === '') {
                continue;
            }

            $this->assertSafePath($path);
            $storage = Storage::disk($disk);
            if (! $storage->exists($path)) {
                throw new RuntimeException("Sync file [{$table}.{$column}] is missing from the configured storage disk.");
            }

            $contents = $storage->get($path);
            if (strlen($contents) > 20 * 1024 * 1024) {
                throw new RuntimeException("Sync file [{$table}.{$column}] exceeds the 20 MB transfer limit.");
            }

            $files[$column] = base64_encode($contents);
        }

        return $files;
    }

    /** @param array<string, mixed> $record @param array<string, string> $files */
    public function receive(string $eventId, string $hospitalId, string $table, string $operation, ?array $record, ?array $baseSnapshot, array $files): array
    {
        if (! $this->isSyncable($table) || ! in_array($operation, ['upsert', 'deleted'], true)) {
            throw new ConflictHttpException('This record type or operation is not allowed for synchronization.');
        }

        if ($operation === 'upsert' && (! $record || ! isset($record['id']) || ! $this->isValidId((string) $record['id']))) {
            throw new ConflictHttpException('The synchronized record does not contain a valid UUID.');
        }

        $recordId = (string) ($record['id'] ?? $baseSnapshot['id'] ?? '');
        if (! $this->isValidId($recordId)) {
            throw new ConflictHttpException('The synchronized record ID is invalid.');
        }

        if ($record !== null && array_diff(array_keys($record), $this->records()[$table]) !== []) {
            throw new ConflictHttpException('The synchronized record contains columns outside the allowlist.');
        }

        if ($baseSnapshot !== null && array_diff(array_keys($baseSnapshot), $this->records()[$table]) !== []) {
            throw new ConflictHttpException('The synchronized baseline contains columns outside the allowlist.');
        }

        $notifyDoctor = false;
        $notifyNurses = false;
        $notifyPatientOfPayment = false;
        $notifyBillingOfCharge = false;
        $result = DB::transaction(function () use ($eventId, $hospitalId, $table, $operation, $record, $baseSnapshot, $files, $recordId, &$notifyDoctor, &$notifyNurses, &$notifyPatientOfPayment, &$notifyBillingOfCharge): array {
            $receipt = DB::table('hospital_sync_receipts')->where('id', $eventId)->first();
            if ($receipt) {
                if ((string) $receipt->hospital_id !== $hospitalId || $receipt->record_type !== $table || (string) $receipt->record_id !== $recordId) {
                    throw new ConflictHttpException('This sync event ID has already been used for another record.');
                }

                return ['duplicate' => true];
            }

            $existing = DB::table($table)->where('id', $recordId)->first();
            if ($existing && (string) $existing->hospital_id !== $hospitalId) {
                throw new ConflictHttpException('This record ID belongs to another hospital.');
            }

            $state = DB::table('hospital_sync_states')
                ->where('hospital_id', $hospitalId)
                ->where('record_type', $table)
                ->where('record_id', $recordId)
                ->first();
            $expected = $baseSnapshot ?? ($state?->payload ? json_decode($state->payload, true, flags: JSON_THROW_ON_ERROR) : null);
            if ($existing && ($expected === null || ! $this->snapshotMatches((array) $existing, $expected))) {
                throw new ConflictHttpException('The central record changed since the local copy last synchronized. Review both records.');
            }

            if ($operation === 'deleted') {
                if ($existing) {
                    $this->deleteFiles($table, (array) $existing);
                    DB::table($table)->where('id', $recordId)->where('hospital_id', $hospitalId)->delete();
                }

                DB::table('hospital_sync_states')->where('hospital_id', $hospitalId)->where('record_type', $table)->where('record_id', $recordId)->delete();
            } else {
                $notifyDoctor = $table === 'visits'
                    && ($record['status'] ?? null) === VisitStatus::WaitingDoctor->value
                    && (! $existing || $existing->status !== VisitStatus::WaitingDoctor->value);
                $notifyNurses = $table === 'visits'
                    && ($record['status'] ?? null) === VisitStatus::WaitingTriage->value
                    && (! $existing || $existing->status !== VisitStatus::WaitingTriage->value);
                $notifyPatientOfPayment = $table === 'payments' && ! $existing;
                $notifyBillingOfCharge = $table === 'invoice_items'
                    && ! $existing
                    && ($record['category'] ?? null) !== 'registration'
                    && (float) ($record['total'] ?? 0) > 0;
                $this->assertForeignKeysBelongToHospital($table, $record, $hospitalId);
                $row = $record;
                $row['hospital_id'] = $hospitalId;
                if ($existing) {
                    DB::table($table)->where('id', $recordId)->where('hospital_id', $hospitalId)->update($row + ['updated_at' => now()]);
                } else {
                    DB::table($table)->insert($row + ['created_at' => now(), 'updated_at' => now()]);
                }

                $this->writeFiles($table, $record, $files, $existing ? (array) $existing : []);
                $this->storeState($hospitalId, $table, $recordId, $record, $state);
            }

            DB::table('hospital_sync_receipts')->insert([
                'id' => $eventId,
                'hospital_id' => $hospitalId,
                'record_type' => $table,
                'record_id' => $recordId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return ['duplicate' => false];
        }, 3);

        if ($notifyDoctor) {
            $visit = Visit::query()
                ->where('hospital_id', $hospitalId)
                ->whereKey($recordId)
                ->with('patient')
                ->first();

            if ($visit) {
                app(WorkflowNotificationService::class)->doctorsFor(
                    $visit,
                    'Patient ready for consultation',
                    "{$visit->patient->full_name} ({$visit->patient->hospital_number}) has completed triage and is waiting for a doctor.",
                );
            }
        }

        if ($notifyNurses) {
            $visit = Visit::query()
                ->where('hospital_id', $hospitalId)
                ->whereKey($recordId)
                ->with('patient')
                ->first();

            if ($visit) {
                app(WorkflowNotificationService::class)->nursesFor(
                    $visit,
                    'New patient check-in',
                    "{$visit->patient->full_name} ({$visit->patient->hospital_number}) checked in and is awaiting consultation payment before triage.",
                );
            }
        }

        if ($notifyBillingOfCharge) {
            $invoice = DB::table('invoices')
                ->where('hospital_id', $hospitalId)
                ->where('id', $record['invoice_id'])
                ->first(['id', 'patient_id']);
            $patient = $invoice
                ? Patient::query()
                    ->where('hospital_id', $hospitalId)
                    ->whereKey($invoice->patient_id)
                    ->first()
                : null;

            if ($invoice && $patient) {
                $chargeLabel = match ($record['category'] ?? null) {
                    'drug' => 'Drug',
                    'emergency_item' => 'A&E item',
                    default => (string) ($record['description'] ?? 'charge'),
                };

                app(WorkflowNotificationService::class)->billing(
                    $hospitalId,
                    'New charge awaiting payment',
                    "A {$chargeLabel} charge for {$patient->full_name} ({$patient->hospital_number}) was added to Billing.",
                );
            }
        }

        if ($notifyPatientOfPayment) {
            $invoice = DB::table('invoices')
                ->where('hospital_id', $hospitalId)
                ->where('id', $record['invoice_id'])
                ->first(['id', 'patient_id']);
            $patient = $invoice
                ? Patient::query()
                    ->where('hospital_id', $hospitalId)
                    ->whereKey($invoice->patient_id)
                    ->with('user')
                    ->first()
                : null;
            $patientUser = $patient?->user;
            $patientPortalEnabled = DB::table('hospital_modules')
                ->where('hospital_id', $hospitalId)
                ->where('module', 'patient_portal')
                ->where('enabled', true)
                ->exists();

            if ($patientUser && $patientPortalEnabled) {
                $patientUser->notify(new HospitalActionNotification(
                    'Payment received',
                    'A payment of ₦'.number_format((float) $record['amount'], 2).' was recorded for your invoice.',
                    route('portal.invoices.show', $invoice->id),
                    'receipt',
                ));
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $incoming @param array<string, mixed> $expected */
    private function snapshotMatches(array $incoming, array $expected): bool
    {
        foreach ($expected as $column => $value) {
            $current = $incoming[$column] ?? null;
            if (is_bool($value)) {
                $current = filter_var($current, FILTER_VALIDATE_BOOLEAN);
            } elseif ($current !== null && $value !== null) {
                $current = (string) $current;
                $value = (string) $value;
            }

            if ($current !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $record */
    private function assertForeignKeysBelongToHospital(string $table, array $record, string $hospitalId): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (count($foreignKey['columns']) !== 1 || count($foreignKey['foreign_columns']) !== 1) {
                continue;
            }

            $value = $record[$foreignKey['columns'][0]] ?? null;
            if ($value === null) {
                continue;
            }

            $parentTable = $foreignKey['foreign_table'];
            $query = DB::table($parentTable)->where($foreignKey['foreign_columns'][0], $value);
            if ($parentTable === 'hospitals') {
                $query->where('id', $hospitalId);
            } elseif (Schema::hasColumn($parentTable, 'hospital_id')) {
                $query->where('hospital_id', $hospitalId);
            }

            if (! $query->exists()) {
                throw new ConflictHttpException("The parent for [{$table}.{$foreignKey['columns'][0]}] is absent or belongs to another hospital.");
            }
        }
    }

    /** @param array<string, mixed> $record @param array<string, string> $files @param array<string, mixed> $old */
    private function writeFiles(string $table, array $record, array $files, array $old): void
    {
        foreach ((array) config("offline_sync.files.{$table}", []) as $column => $disk) {
            $path = $record[$column] ?? null;
            if (isset($files[$column])) {
                $decoded = base64_decode($files[$column], true);
                if ($decoded === false || strlen($decoded) > 20 * 1024 * 1024 || ! is_string($path)) {
                    throw new ConflictHttpException("The file data for [{$table}.{$column}] is invalid.");
                }

                $this->assertSafePath($path);
                Storage::disk($disk)->put($path, $decoded);
            }

            if (isset($old[$column]) && $old[$column] !== $path && is_string($old[$column]) && $old[$column] !== '') {
                $this->assertSafePath($old[$column]);
                Storage::disk($disk)->delete($old[$column]);
            }
        }
    }

    /** @param array<string, mixed> $old */
    private function deleteFiles(string $table, array $old): void
    {
        foreach ((array) config("offline_sync.files.{$table}", []) as $column => $disk) {
            if (is_string($old[$column] ?? null) && $old[$column] !== '') {
                $this->assertSafePath($old[$column]);
                Storage::disk($disk)->delete($old[$column]);
            }
        }
    }

    private function assertSafePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
            throw new ConflictHttpException('A synchronized file path is invalid.');
        }
    }

    /** @param array<string, mixed> $record @param object|null $state */
    private function storeState(string $hospitalId, string $table, string $recordId, array $record, ?object $state): void
    {
        DB::table('hospital_sync_states')->updateOrInsert(
            ['hospital_id' => $hospitalId, 'record_type' => $table, 'record_id' => $recordId],
            [
                'id' => $state->id ?? (string) Str::uuid(),
                'payload' => json_encode($record, JSON_THROW_ON_ERROR),
                'created_at' => $state->created_at ?? now(),
                'updated_at' => now(),
            ],
        );
    }

    private function isValidId(string $id): bool
    {
        return DB::getDriverName() === 'pgsql' ? Str::isUuid($id) : ctype_digit($id);
    }
}
