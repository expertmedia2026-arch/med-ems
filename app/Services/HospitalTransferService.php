<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class HospitalTransferService
{
    /** @var list<string> */
    private const INTERNAL_SYNC_TABLES = [
        'patient_sync_outbox',
        'patient_sync_receipts',
        'patient_sync_states',
        'sync_change_log',
        'patient_sync_pull_cursors',
        'patient_sync_conflicts',
        'hospital_sync_outbox',
        'hospital_sync_receipts',
        'hospital_sync_states',
        'hospital_sync_conflicts',
        'hospital_patient_number_sequences',
    ];

    /** @return array{hospital_id: string, row_counts: array<string, int>} */
    public function export(string $hospitalId, string $path, bool $enableOffline = false): array
    {
        $hospital = DB::table('hospitals')->where('id', $hospitalId)->first();

        if (! $hospital) {
            throw new RuntimeException('The selected hospital does not exist.');
        }

        if (! (bool) $hospital->offline_enabled && ! $enableOffline) {
            throw new RuntimeException('Enable offline mode for this hospital before exporting it.');
        }

        if ($enableOffline && ! (bool) $hospital->offline_enabled) {
            DB::table('hospitals')->where('id', $hospitalId)->update([
                'offline_enabled' => true,
                'updated_at' => now(),
            ]);
        }

        $tables = $this->orderedTenantTables();
        $rowsByTable = [];
        $rowCounts = [];

        foreach ($tables as $table) {
            $query = DB::table($table);

            if ($table === 'hospitals') {
                $query->where('id', $hospitalId);
            } else {
                $query->where('hospital_id', $hospitalId);
            }

            if ($table === 'users') {
                $query->where('is_global_admin', false)->where('is_platform_super_admin', false);
            }

            $rowsByTable[$table] = $query->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
            $rowCounts[$table] = count($rowsByTable[$table]);
        }

        $rowsByTable = $this->sanitizeMissingNullableTenantReferences($rowsByTable);
        $files = $this->collectFiles($rowsByTable);

        if ($rowCounts['hospitals'] !== 1) {
            throw new RuntimeException('The export must contain exactly one hospital.');
        }

        $payload = [
            'format' => 'medems-hospital-snapshot',
            'version' => 3,
            'exported_at' => now()->toIso8601String(),
            'hospital_id' => $hospitalId,
            'scope' => 'all rows belonging to this hospital and configured uploaded files; platform-only accounts, sessions and access tokens are excluded',
            'tables' => $rowsByTable,
            'files' => $files,
        ];

        $this->writeJson($path, $payload);

        return ['hospital_id' => $hospitalId, 'row_counts' => $rowCounts];
    }

    /** @return array{hospital_id: string, inserted: int, unchanged: int} */
    public function import(string $path): array
    {
        if (! config('offline.is_local_server')) {
            throw new RuntimeException('Import is allowed only when IS_LOCAL_SERVER=true.');
        }

        $payload = $this->readJson($path);
        $hospitalId = $payload['hospital_id'] ?? null;

        if (! is_string($hospitalId) || ! $this->isValidId($hospitalId)) {
            throw new RuntimeException('The transfer file does not contain a valid hospital ID.');
        }

        if ((string) config('offline.hospital_id') !== $hospitalId) {
            throw new RuntimeException('HOSPITAL_ID must match the hospital ID in the transfer file.');
        }

        $tables = $payload['tables'] ?? null;
        $expectedTables = $this->orderedTenantTables();

        if (! is_array($tables)
            || array_diff(array_keys($tables), $expectedTables) !== []
            || array_diff($expectedTables, array_keys($tables)) !== []) {
            throw new RuntimeException('The transfer file table list does not match this application schema. Use the same app version on both servers.');
        }

        if (count($tables['hospitals'] ?? []) !== 1) {
            throw new RuntimeException('The transfer file must contain exactly one hospital row.');
        }

        $files = $this->validateTransferFiles($tables, $payload['files'] ?? null, (int) $payload['version']);

        $inserted = 0;
        $unchanged = 0;
        $deferredRows = [];

        DB::transaction(function () use ($tables, $expectedTables, $hospitalId, &$inserted, &$unchanged, &$deferredRows): void {
            foreach ($expectedTables as $table) {
                foreach ($tables[$table] as $row) {
                    if (! is_array($row)) {
                        throw new RuntimeException("The transfer file contains an invalid row for [{$table}].");
                    }

                    $this->validateRow($table, $row, $hospitalId);
                    $existing = DB::table($table)->where('id', $row['id'])->first();

                    if ($existing) {
                        if (! $this->rowsMatch($table, (array) $existing, $row)) {
                            throw new RuntimeException("Import conflict: [{$table}] row [{$row['id']}] already exists with different data. No rows were imported.");
                        }

                        if ($table === 'patients') {
                            $this->recordPatientSyncBaseline($hospitalId, $row);
                        } elseif (isset(config('offline_sync.records')[$table])) {
                            $this->recordHospitalRecordBaseline($hospitalId, $table, $row);
                        }

                        $unchanged++;

                        continue;
                    }

                    $insertRow = $row;
                    foreach ($this->foreignKeys($table) as $foreignKey) {
                        foreach ($this->missingNullableForeignKeys($table, $insertRow, $foreignKey, $expectedTables) as $deferred) {
                            $deferredRows[] = [$table, $row['id'], ...$deferred];
                            $insertRow[$deferred[0]] = null;
                        }
                    }

                    DB::table($table)->insert($insertRow);
                    if ($table === 'patients') {
                        $this->recordPatientSyncBaseline($hospitalId, $row);
                    } elseif (isset(config('offline_sync.records')[$table])) {
                        $this->recordHospitalRecordBaseline($hospitalId, $table, $row);
                    }
                    $inserted++;
                }
            }

            foreach ($deferredRows as [$table, $id, $column, $value, $parentTable, $localColumns, $parentColumns]) {
                if (! $this->foreignRowExists($parentTable, $localColumns, $parentColumns, [$value])) {
                    DB::table($table)->where('id', $id)->update([$column => null]);
                } else {
                    DB::table($table)->where('id', $id)->update([$column => $value]);
                }

                $actualRow = DB::table($table)->where('id', $id)->first();
                if ($actualRow && $table === 'patients') {
                    $this->recordPatientSyncBaseline($hospitalId, (array) $actualRow);
                } elseif ($actualRow && isset(config('offline_sync.records')[$table])) {
                    $this->recordHospitalRecordBaseline($hospitalId, $table, (array) $actualRow);
                }
            }
        });

        $this->restoreFiles($files);

        $this->repairLegacyIdSequences();

        return ['hospital_id' => $hospitalId, 'inserted' => $inserted, 'unchanged' => $unchanged];
    }

    public function repairLegacyIdSequences(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            return 0;
        }

        $repaired = 0;

        foreach (Schema::getTableListing('public', false) as $table) {
            if (! Schema::hasColumn($table, 'legacy_id')) {
                continue;
            }

            $sequence = DB::selectOne('SELECT pg_get_serial_sequence(?, ?) AS sequence', [$table, 'legacy_id'])?->sequence;
            if (! is_string($sequence) || $sequence === '') {
                continue;
            }

            $maximum = DB::table($table)->max('legacy_id');
            DB::selectOne('SELECT setval(?::regclass, ?, ?)', [$sequence, max(1, (int) ($maximum ?? 1)), $maximum !== null]);
            $repaired++;
        }

        return $repaired;
    }

    /** @return list<string> */
    private function orderedTenantTables(): array
    {
        $schema = DB::getDriverName() === 'pgsql' ? 'public' : null;
        $tenantTables = ['hospitals'];

        foreach (Schema::getTableListing($schema, false) as $table) {
            if ($table !== 'hospitals'
                && ! in_array($table, self::INTERNAL_SYNC_TABLES, true)
                && Schema::hasColumn($table, 'hospital_id')) {
                $tenantTables[] = $table;
            }
        }

        $tenantTables = array_values(array_unique($tenantTables));
        $dependencies = [];

        foreach ($tenantTables as $table) {
            $dependencies[$table] = [];
            $nullableColumns = collect(Schema::getColumns($table))
                ->filter(fn (array $column): bool => $column['nullable'])
                ->pluck('name')
                ->all();

            foreach ($this->foreignKeys($table) as $foreignKey) {
                $parentTable = $foreignKey['foreign_table'];
                $optionalSingleColumnForeignKey = count($foreignKey['columns']) === 1
                    && in_array($foreignKey['columns'][0], $nullableColumns, true);
                if ($optionalSingleColumnForeignKey) {
                    continue;
                }

                if ($parentTable !== $table && in_array($parentTable, $tenantTables, true)) {
                    $dependencies[$table][$parentTable] = true;
                }
            }
        }

        $ordered = ['hospitals'];
        $pending = array_values(array_diff($tenantTables, $ordered));

        while ($pending !== []) {
            $ready = [];
            foreach ($pending as $table) {
                $remainingParents = array_diff(array_keys($dependencies[$table]), $ordered);
                if ($remainingParents === []) {
                    $ready[] = $table;
                }
            }

            if ($ready === []) {
                array_push($ordered, ...$pending);
                break;
            }

            foreach ($ready as $table) {
                $ordered[] = $table;
            }
            $pending = array_values(array_diff($pending, $ready));
        }

        foreach ($ordered as $table) {
            if (! in_array('id', Schema::getColumnListing($table), true)) {
                throw new RuntimeException("Hospital transfer requires [{$table}] to have a stable id column.");
            }
        }

        return $ordered;
    }

    /** @return list<array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}> */
    private function foreignKeys(string $table): array
    {
        return Schema::getForeignKeys($table);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $rowsByTable
     * @return array<string, list<array<string, mixed>>>
     */
    private function sanitizeMissingNullableTenantReferences(array $rowsByTable): array
    {
        foreach ($rowsByTable as $table => &$rows) {
            $nullableColumns = collect(Schema::getColumns($table))
                ->filter(fn (array $column): bool => $column['nullable'])
                ->pluck('name')
                ->all();

            foreach ($this->foreignKeys($table) as $foreignKey) {
                $parentTable = $foreignKey['foreign_table'];
                if (! array_key_exists($parentTable, $rowsByTable)) {
                    continue;
                }

                foreach ($rows as &$row) {
                    $values = array_map(fn (string $column): mixed => $row[$column] ?? null, $foreignKey['columns']);
                    if (in_array(null, $values, true)) {
                        continue;
                    }

                    $parentExists = collect($rowsByTable[$parentTable])->contains(
                        fn (array $parentRow): bool => collect($foreignKey['foreign_columns'])->every(
                            fn (string $column, int $index): bool => (string) ($parentRow[$column] ?? '') === (string) $values[$index],
                        ),
                    );
                    if ($parentExists) {
                        continue;
                    }

                    if (count($foreignKey['columns']) === 1 && in_array($foreignKey['columns'][0], $nullableColumns, true)) {
                        $row[$foreignKey['columns'][0]] = null;

                        continue;
                    }

                    throw new RuntimeException("The export contains [{$table}.".implode(',', $foreignKey['columns'])."] without its parent [{$parentTable}].");
                }
                unset($row);
            }
        }
        unset($rows);

        return $rowsByTable;
    }

    /** @param array<string, mixed> $row */
    private function recordPatientSyncBaseline(string $hospitalId, array $row): void
    {
        $existingState = DB::table('patient_sync_states')
            ->where('hospital_id', $hospitalId)
            ->where('patient_id', $row['id'])
            ->first();
        $payload = PatientSyncOutboxService::patientPayload($row);

        DB::table('patient_sync_states')->updateOrInsert(
            ['hospital_id' => $hospitalId, 'patient_id' => $row['id']],
            [
                'id' => $existingState->id ?? (string) Str::uuid(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $existingState->created_at ?? now(),
                'updated_at' => now(),
            ],
        );
    }

    /** @param array<string, mixed> $row */
    private function recordHospitalRecordBaseline(string $hospitalId, string $table, array $row): void
    {
        $state = DB::table('hospital_sync_states')->where('hospital_id', $hospitalId)
            ->where('record_type', $table)->where('record_id', $row['id'])->first();
        $payload = app(HospitalRecordSyncService::class)->snapshot($table, $row);
        DB::table('hospital_sync_states')->updateOrInsert(
            ['hospital_id' => $hospitalId, 'record_type' => $table, 'record_id' => $row['id']],
            [
                'id' => $state->id ?? (string) Str::uuid(),
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                'created_at' => $state->created_at ?? now(),
                'updated_at' => now(),
            ],
        );
    }

    /** @param array<string, list<array<string, mixed>>> $rowsByTable @return array<string, array<string, array<string, string>>> */
    private function collectFiles(array $rowsByTable): array
    {
        $files = [];

        foreach ((array) config('offline_sync.files', []) as $table => $columns) {
            foreach ($rowsByTable[$table] ?? [] as $row) {
                foreach ($columns as $column => $disk) {
                    $path = $row[$column] ?? null;
                    if (! is_string($path) || $path === '') {
                        continue;
                    }

                    $this->assertSafeStoragePath($path);
                    $storage = Storage::disk($disk);
                    if (! $storage->exists($path)) {
                        throw new RuntimeException("The uploaded file [{$table}.{$column}] for record [{$row['id']}] is missing from storage.");
                    }

                    $contents = $storage->get($path);
                    if (strlen($contents) > 20 * 1024 * 1024) {
                        throw new RuntimeException("The uploaded file [{$table}.{$column}] for record [{$row['id']}] exceeds the 20 MB transfer limit.");
                    }

                    $files[$table][(string) $row['id']][$column] = base64_encode($contents);
                }
            }
        }

        return $files;
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $tables
     * @return list<array{disk: string, path: string, contents: string}>
     */
    private function validateTransferFiles(array $tables, mixed $files, int $version): array
    {
        if ($version === 2) {
            foreach ((array) config('offline_sync.files', []) as $table => $columns) {
                foreach ($tables[$table] ?? [] as $row) {
                    foreach ($columns as $column => $_disk) {
                        if (is_string($row[$column] ?? null) && $row[$column] !== '') {
                            throw new RuntimeException('This older hospital export contains uploaded file paths but no file contents. Re-export the hospital on the Mac using the updated application.');
                        }
                    }
                }
            }

            return [];
        }

        if (! is_array($files)) {
            throw new RuntimeException('The hospital transfer file does not contain its uploaded file data. Export it again from the Mac.');
        }

        $allowedFiles = (array) config('offline_sync.files', []);
        $rowsById = [];
        foreach ($tables as $table => $rows) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $rowsById[$table][(string) $row['id']] = $row;
                }
            }
        }

        $validated = [];
        foreach ($files as $table => $records) {
            if (! isset($allowedFiles[$table]) || ! is_array($records)) {
                throw new RuntimeException('The hospital transfer file contains unsupported uploaded file data.');
            }

            foreach ($records as $recordId => $columns) {
                $row = $rowsById[$table][(string) $recordId] ?? null;
                if (! is_array($row) || ! is_array($columns)) {
                    throw new RuntimeException('The hospital transfer file contains uploaded files for an unknown record.');
                }

                foreach ($columns as $column => $encoded) {
                    if (! isset($allowedFiles[$table][$column]) || ! is_string($encoded)
                        || ! is_string($row[$column] ?? null) || $row[$column] === '') {
                        throw new RuntimeException('The hospital transfer file contains an invalid uploaded file entry.');
                    }

                    $path = $row[$column];
                    $this->assertSafeStoragePath($path);
                    $contents = base64_decode($encoded, true);
                    if ($contents === false || strlen($contents) > 20 * 1024 * 1024) {
                        throw new RuntimeException("The uploaded file [{$table}.{$column}] is invalid or exceeds the 20 MB transfer limit.");
                    }

                    $validated[] = [
                        'disk' => $allowedFiles[$table][$column],
                        'path' => $path,
                        'contents' => $contents,
                    ];
                }
            }
        }

        foreach ($allowedFiles as $table => $columns) {
            foreach ($tables[$table] ?? [] as $row) {
                foreach ($columns as $column => $_disk) {
                    $path = $row[$column] ?? null;
                    if (is_string($path) && $path !== '' && ! isset($files[$table][$row['id']][$column])) {
                        throw new RuntimeException("The uploaded file [{$table}.{$column}] for record [{$row['id']}] is missing from the transfer file. Export it again from the Mac.");
                    }
                }
            }
        }

        return $validated;
    }

    /** @param list<array{disk: string, path: string, contents: string}> $files */
    private function restoreFiles(array $files): void
    {
        foreach ($files as $file) {
            if (! Storage::disk($file['disk'])->put($file['path'], $file['contents'])) {
                throw new RuntimeException("Could not restore uploaded file [{$file['path']}].");
            }
        }
    }

    private function assertSafeStoragePath(string $path): void
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
            throw new RuntimeException('The hospital transfer contains an unsafe uploaded file path.');
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{name: string|null, columns: list<string>, foreign_schema: string|null, foreign_table: string, foreign_columns: list<string>, on_update: string|null, on_delete: string|null}  $foreignKey
     * @param  list<string>  $transferTables
     * @return list<array{0: string, 1: mixed, 2: string, 3: list<string>, 4: list<string>}>
     */
    private function missingNullableForeignKeys(string $table, array $row, array $foreignKey, array $transferTables): array
    {
        if (! in_array($foreignKey['foreign_table'], $transferTables, true)) {
            return [];
        }

        $nullableColumns = collect(Schema::getColumns($table))->filter(fn (array $column): bool => $column['nullable'])->pluck('name')->all();
        $deferred = [];

        foreach ($foreignKey['columns'] as $index => $column) {
            $value = $row[$column] ?? null;
            if ($value === null) {
                continue;
            }

            $localColumns = $foreignKey['columns'];
            $parentColumns = $foreignKey['foreign_columns'];
            $values = array_map(fn (string $localColumn): mixed => $row[$localColumn] ?? null, $localColumns);

            if ($this->foreignRowExists($foreignKey['foreign_table'], $localColumns, $parentColumns, $values)) {
                continue;
            }

            if (count($localColumns) !== 1 || count($parentColumns) !== 1 || ! in_array($column, $nullableColumns, true)) {
                throw new RuntimeException("Required parent for [{$table}.{$column}] is not present. Export/import the parent hospital records first.");
            }

            $deferred[] = [$column, $value, $foreignKey['foreign_table'], $localColumns, $parentColumns];
        }

        return $deferred;
    }

    /** @param list<string> $localColumns @param list<string> $parentColumns @param list<mixed> $values */
    private function foreignRowExists(string $parentTable, array $localColumns, array $parentColumns, array $values): bool
    {
        if (count($localColumns) !== count($parentColumns) || count($parentColumns) !== count($values)) {
            throw new RuntimeException("The foreign-key definition for [{$parentTable}] is not supported.");
        }

        $query = DB::table($parentTable);
        foreach ($parentColumns as $index => $parentColumn) {
            $query->where($parentColumn, $values[$index]);
        }

        return $query->exists();
    }

    /** @param array<string, mixed> $row */
    private function validateRow(string $table, array $row, string $hospitalId): void
    {
        $columns = Schema::getColumnListing($table);
        if (array_diff(array_keys($row), $columns) !== []) {
            throw new RuntimeException("The transfer file contains unsupported columns for [{$table}].");
        }

        if (! isset($row['id']) || ! $this->isValidId((string) $row['id'])) {
            throw new RuntimeException("The transfer file contains an invalid ID in [{$table}].");
        }

        if ($table !== 'hospitals' && (string) ($row['hospital_id'] ?? '') !== $hospitalId) {
            throw new RuntimeException("The transfer file contains a [{$table}] row outside the selected hospital.");
        }

        if ($table === 'hospitals' && (string) $row['id'] !== $hospitalId) {
            throw new RuntimeException('The hospital row ID does not match the transfer metadata.');
        }

        if ($table === 'users' && (
            filter_var($row['is_global_admin'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || filter_var($row['is_platform_super_admin'] ?? false, FILTER_VALIDATE_BOOLEAN)
        )) {
            throw new RuntimeException('The transfer file contains a platform administrator account.');
        }
    }

    /** @param array<string, mixed> $existing @param array<string, mixed> $incoming */
    private function rowsMatch(string $table, array $existing, array $incoming): bool
    {
        foreach ($incoming as $column => $value) {
            $type = Schema::getColumnType($table, $column);
            $current = $existing[$column] ?? null;

            if ($type === 'json' || $type === 'jsonb') {
                $current = $this->normaliseJson($current);
                $value = $this->normaliseJson($value);
            } elseif (in_array($type, ['boolean', 'bool'], true)) {
                $current = filter_var($current, FILTER_VALIDATE_BOOLEAN);
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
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

    private function normaliseJson(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function writeJson(string $path, array $payload): void
    {
        $safePath = $this->safePath($path);
        $fullPath = storage_path('app/'.$safePath);
        $directory = dirname($fullPath);

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the hospital transfer directory.');
        }

        if (file_put_contents($fullPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Could not write the hospital transfer file.');
        }

        chmod($fullPath, 0600);
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $fullPath = storage_path('app/'.$this->safePath($path));
        $contents = is_file($fullPath) ? file_get_contents($fullPath) : false;

        if ($contents === false) {
            throw new RuntimeException('The hospital transfer file was not found under storage/app.');
        }

        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('The hospital transfer file is not valid JSON.');
        }

        if (! is_array($payload) || ($payload['format'] ?? null) !== 'medems-hospital-snapshot' || ! in_array($payload['version'] ?? null, [2, 3], true)) {
            throw new RuntimeException('The hospital transfer file format or version is not supported.');
        }

        return $payload;
    }

    private function safePath(string $path): string
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\')) {
            throw new RuntimeException('Use a relative transfer file path under storage/app without parent-directory segments.');
        }

        return $path;
    }

    private function isValidId(string $id): bool
    {
        return DB::getDriverName() === 'pgsql' ? Str::isUuid($id) : ctype_digit($id);
    }
}
