<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MAP_TABLE = 'phase_one_uuid_key_map';

    private const LEGACY_UNIQUE_SUFFIX = '_legacy_id_unique';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $tables = $this->domainTables();

        if ($tables === []) {
            throw new RuntimeException('No hospital data tables were found for UUID migration.');
        }

        $this->assertQueueIsEmpty();
        $this->convertToUuids($tables);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->assertQueueIsEmpty();
        $this->convertToLegacyIntegers($this->domainTables());
    }

    /**
     * @return list<string>
     */
    private function domainTables(): array
    {
        $tables = [];

        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $table = (new $class)->getTable();

            if (Schema::hasTable($table) && Schema::hasColumn($table, 'id')) {
                $tables[] = $table;
            }
        }

        if (Schema::hasTable('appointment_lab_test')) {
            $tables[] = 'appointment_lab_test';
        }

        return array_values(array_unique($tables));
    }

    /**
     * @param  list<string>  $tables
     */
    private function convertToUuids(array $tables): void
    {
        foreach ($tables as $table) {
            if (Schema::hasColumn($table, 'legacy_id')) {
                throw new RuntimeException("The {$table}.legacy_id column already exists; UUID conversion was stopped.");
            }
        }

        $this->createKeyMap($tables, false);
        $links = $this->uuidLinks($tables);

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE '.$this->table($table).' ADD COLUMN "__phase1_uuid_id" uuid');
            DB::statement('UPDATE '.$this->table($table).' AS source SET "__phase1_uuid_id" = mapping.uuid_id FROM "'.self::MAP_TABLE.'" AS mapping WHERE mapping.table_name = ? AND mapping.legacy_id = source.id', [$table]);
            DB::statement('ALTER TABLE '.$this->table($table).' ALTER COLUMN "__phase1_uuid_id" SET NOT NULL');
        }

        foreach ($links as $link) {
            $shadow = $this->linkShadowColumn($link['column'], 'uuid');
            if (! Schema::hasColumn($link['table'], $shadow)) {
                DB::statement('ALTER TABLE '.$this->table($link['table']).' ADD COLUMN '.$this->identifier($shadow).' uuid');
            }

            $this->populateShadowColumn($link, $shadow, false);
        }

        $constraints = $this->constraintsFor($tables, $links);
        $indexes = $this->indexesFor($tables, $links);
        $this->dropIndexes($indexes);
        $this->dropConstraints($constraints);

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE '.$this->table($table).' RENAME COLUMN "id" TO "legacy_id"');
            DB::statement('ALTER TABLE '.$this->table($table).' RENAME COLUMN "__phase1_uuid_id" TO "id"');
            DB::statement('ALTER TABLE '.$this->table($table).' ALTER COLUMN "id" SET DEFAULT gen_random_uuid()');
        }

        foreach ($this->uniqueLinks($links) as $link) {
            $shadow = $this->linkShadowColumn($link['column'], 'uuid');
            $nullable = $link['nullable'];
            DB::statement('ALTER TABLE '.$this->table($link['table']).' DROP COLUMN '.$this->identifier($link['column']));
            DB::statement('ALTER TABLE '.$this->table($link['table']).' RENAME COLUMN '.$this->identifier($shadow).' TO '.$this->identifier($link['column']));

            if (! $nullable) {
                DB::statement('ALTER TABLE '.$this->table($link['table']).' ALTER COLUMN '.$this->identifier($link['column']).' SET NOT NULL');
            }
        }

        $this->restoreConstraints($constraints, false);
        $this->restoreIndexes($indexes);

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE '.$this->table($table).' ADD CONSTRAINT '.$this->identifier($table.self::LEGACY_UNIQUE_SUFFIX).' UNIQUE ("legacy_id")');
        }
    }

    /**
     * @param  list<string>  $tables
     */
    private function convertToLegacyIntegers(array $tables): void
    {
        foreach ($tables as $table) {
            if (! Schema::hasColumn($table, 'legacy_id')) {
                throw new RuntimeException("The {$table}.legacy_id column is missing; UUID rollback was stopped.");
            }
        }

        $this->createKeyMap($tables, true);
        $links = $this->uuidLinks($tables, true);

        foreach ($links as $link) {
            $shadow = $this->linkShadowColumn($link['column'], 'legacy');
            if (! Schema::hasColumn($link['table'], $shadow)) {
                DB::statement('ALTER TABLE '.$this->table($link['table']).' ADD COLUMN '.$this->identifier($shadow).' bigint');
            }

            $this->populateShadowColumn($link, $shadow, true);
        }

        $constraints = $this->constraintsFor($tables, $links);
        $indexes = $this->indexesFor($tables, $links);
        $this->dropIndexes($indexes);
        $this->dropConstraints($constraints);

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE '.$this->table($table).' DROP CONSTRAINT IF EXISTS '.$this->identifier($table.self::LEGACY_UNIQUE_SUFFIX));
        }

        foreach ($this->uniqueLinks($links) as $link) {
            $shadow = $this->linkShadowColumn($link['column'], 'legacy');
            DB::statement('ALTER TABLE '.$this->table($link['table']).' DROP COLUMN '.$this->identifier($link['column']));
            DB::statement('ALTER TABLE '.$this->table($link['table']).' RENAME COLUMN '.$this->identifier($shadow).' TO '.$this->identifier($link['column']));

            if (! $link['nullable']) {
                DB::statement('ALTER TABLE '.$this->table($link['table']).' ALTER COLUMN '.$this->identifier($link['column']).' SET NOT NULL');
            }
        }

        foreach ($tables as $table) {
            DB::statement('ALTER TABLE '.$this->table($table).' DROP COLUMN "id"');
            DB::statement('ALTER TABLE '.$this->table($table).' RENAME COLUMN "legacy_id" TO "id"');
        }

        $this->restoreConstraints($constraints, true);
        $this->restoreIndexes($indexes);
    }

    /**
     * @param  list<string>  $tables
     */
    private function createKeyMap(array $tables, bool $reverse): void
    {
        DB::statement('CREATE TEMPORARY TABLE "'.self::MAP_TABLE.'" (table_name text NOT NULL, legacy_id bigint NOT NULL, uuid_id uuid NOT NULL, PRIMARY KEY (table_name, legacy_id), UNIQUE (table_name, uuid_id)) ON COMMIT DROP');

        foreach ($tables as $table) {
            if ($reverse) {
                DB::statement('INSERT INTO "'.self::MAP_TABLE.'" (table_name, legacy_id, uuid_id) SELECT ?, legacy_id, id FROM '.$this->table($table), [$table]);
            } else {
                DB::statement('INSERT INTO "'.self::MAP_TABLE.'" (table_name, legacy_id, uuid_id) SELECT ?, id, gen_random_uuid() FROM '.$this->table($table), [$table]);
            }
        }
    }

    /**
     * @param  list<string>  $tables
     * @return list<array{table: string, column: string, target: string, nullable: bool, morph_targets?: array<string, string>}>
     */
    private function uuidLinks(array $tables, bool $reverse = false): array
    {
        $links = [];
        $constraints = DB::select("SELECT tc.table_name, kcu.column_name, ccu.table_name AS referenced_table, c.is_nullable FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name AND tc.constraint_schema = kcu.constraint_schema JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = tc.constraint_name AND ccu.constraint_schema = tc.constraint_schema JOIN information_schema.columns c ON c.table_schema = kcu.table_schema AND c.table_name = kcu.table_name AND c.column_name = kcu.column_name WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.constraint_schema = 'public' AND ccu.column_name = 'id'");

        foreach ($constraints as $constraint) {
            if (in_array($constraint->referenced_table, $tables, true)) {
                $links[$constraint->table_name.'.'.$constraint->column_name] = [
                    'table' => $constraint->table_name,
                    'column' => $constraint->column_name,
                    'target' => $constraint->referenced_table,
                    'nullable' => $constraint->is_nullable === 'YES',
                ];
            }
        }

        foreach (DB::select("SELECT table_name, is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'hospital_id' AND data_type = ?", [$reverse ? 'uuid' : 'bigint']) as $column) {
            $links[$column->table_name.'.hospital_id'] = [
                'table' => $column->table_name,
                'column' => 'hospital_id',
                'target' => 'hospitals',
                'nullable' => $column->is_nullable === 'YES',
            ];
        }

        if (Schema::hasTable('sessions') && Schema::hasColumn('sessions', 'user_id')) {
            $userIdType = $reverse ? 'uuid' : 'bigint';
            $column = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'sessions' AND column_name = 'user_id' AND data_type = ?", [$userIdType]);

            if ($column !== null) {
                $links['sessions.user_id'] = [
                    'table' => 'sessions',
                    'column' => 'user_id',
                    'target' => 'users',
                    'nullable' => $column->is_nullable === 'YES',
                ];
            }
        }

        foreach ([
            ['table' => 'invoice_items', 'type' => 'billable_type', 'id' => 'billable_id'],
            ['table' => 'notifications', 'type' => 'notifiable_type', 'id' => 'notifiable_id'],
            ['table' => 'personal_access_tokens', 'type' => 'tokenable_type', 'id' => 'tokenable_id'],
        ] as $morph) {
            if (! Schema::hasTable($morph['table']) || ! Schema::hasColumn($morph['table'], $morph['id'])) {
                continue;
            }

            $typeColumn = $morph['type'];
            $idColumn = $morph['id'];
            $idType = $reverse ? 'uuid' : 'bigint';
            $id = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = ? AND data_type = ?", [$morph['table'], $idColumn, $idType]);

            if ($id === null) {
                continue;
            }

            foreach (DB::table($morph['table'])->whereNotNull($typeColumn)->distinct()->pluck($typeColumn) as $type) {
                $class = Relation::getMorphedModel($type) ?? $type;

                if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                    throw new RuntimeException("Unknown morph type {$type} in {$morph['table']}.{$typeColumn}.");
                }

                $target = (new $class)->getTable();

                if (! in_array($target, $tables, true)) {
                    throw new RuntimeException("Morph type {$type} points to non-UUID table {$target}.");
                }

                $key = $morph['table'].'.'.$idColumn;
                $links[$key] ??= [
                    'table' => $morph['table'],
                    'column' => $idColumn,
                    'target' => $target,
                    'nullable' => $id->is_nullable === 'YES',
                    'morph_targets' => [],
                ];
                $links[$key]['morph_targets'][$type] = $target;
            }
        }

        return array_values($links);
    }

    /**
     * @param  array{table: string, column: string, target: string, nullable: bool, morph_targets?: array<string, string>}  $link
     */
    private function populateShadowColumn(array $link, string $shadow, bool $reverse): void
    {
        if (isset($link['morph_targets'])) {
            foreach ($link['morph_targets'] as $type => $target) {
                $this->populateShadowColumnForType($link, $shadow, $target, $type, $reverse);
            }

            return;
        }

        $this->populateShadowColumnForType($link, $shadow, $link['target'], null, $reverse);
    }

    /**
     * @param  array{table: string, column: string, target: string, nullable: bool, morph_targets?: array<string, string>}  $link
     */
    private function populateShadowColumnForType(array $link, string $shadow, string $target, ?string $morphType, bool $reverse): void
    {
        $sourceKey = $reverse ? 'uuid_id' : 'legacy_id';
        $targetKey = $reverse ? 'legacy_id' : 'uuid_id';
        $query = 'UPDATE '.$this->table($link['table']).' AS source SET '.$this->identifier($shadow).' = mapping.'.$this->identifier($targetKey).' FROM "'.self::MAP_TABLE.'" AS mapping WHERE mapping.table_name = ? AND mapping.'.$this->identifier($sourceKey).' = source.'.$this->identifier($link['column']);
        $bindings = [$target];

        if ($morphType !== null) {
            $morphColumn = match ($link['table'].'.'.$link['column']) {
                'invoice_items.billable_id' => 'billable_type',
                'notifications.notifiable_id' => 'notifiable_type',
                'personal_access_tokens.tokenable_id' => 'tokenable_type',
                default => throw new RuntimeException('Unexpected polymorphic ID column.'),
            };
            $query .= ' AND source.'.$this->identifier($morphColumn).' = ?';
            $bindings[] = $morphType;
        }

        DB::statement($query, $bindings);

        $condition = 'source.'.$this->identifier($link['column']).' IS NOT NULL AND source.'.$this->identifier($shadow).' IS NULL';
        $missingBindings = [];

        if ($morphType !== null) {
            $condition .= ' AND source.'.$this->identifier($morphColumn).' = ?';
            $missingBindings[] = $morphType;
        }

        $missing = DB::selectOne('SELECT 1 FROM '.$this->table($link['table']).' AS source WHERE '.$condition.' LIMIT 1', $missingBindings);

        if ($missing !== null) {
            throw new RuntimeException("A value in {$link['table']}.{$link['column']} has no matching {$target} record; UUID conversion was stopped.");
        }
    }

    /**
     * @param  list<array{table: string, column: string, target: string, nullable: bool}>  $links
     * @return list<array{table: string, column: string, target: string, nullable: bool}>
     */
    private function uniqueLinks(array $links): array
    {
        $unique = [];

        foreach ($links as $link) {
            $unique[$link['table'].'.'.$link['column']] ??= [
                'table' => $link['table'],
                'column' => $link['column'],
                'target' => $link['target'],
                'nullable' => $link['nullable'],
            ];
        }

        return array_values($unique);
    }

    /**
     * @param  list<string>  $tables
     * @param  list<array{table: string, column: string, target: string, nullable: bool}>  $links
     * @return list<object{constraint_name: string, table_name: string, type: string, definition: string}>
     */
    private function constraintsFor(array $tables, array $links): array
    {
        $tables = array_values(array_unique([...$tables, ...array_column($links, 'table')]));
        $constraints = DB::select("SELECT constraint_record.conname AS constraint_name, local_table.relname AS table_name, constraint_record.contype AS type, pg_get_constraintdef(constraint_record.oid, true) AS definition FROM pg_constraint constraint_record JOIN pg_class local_table ON local_table.oid = constraint_record.conrelid JOIN pg_namespace schema_record ON schema_record.oid = local_table.relnamespace WHERE schema_record.nspname = 'public' AND constraint_record.contype IN ('f', 'p', 'u', 'c')");

        return array_values(array_filter($constraints, function (object $constraint) use ($tables): bool {
            if ($constraint->type === 'f') {
                return in_array($constraint->table_name, $tables, true) || str_contains($constraint->definition, 'REFERENCES ');
            }

            if (! in_array($constraint->table_name, $tables, true)) {
                return false;
            }

            return ! ($constraint->type === 'u' && str_ends_with($constraint->constraint_name, self::LEGACY_UNIQUE_SUFFIX));
        }));
    }

    /**
     * @param  list<string>  $tables
     * @param  list<array{table: string, column: string, target: string, nullable: bool}>  $links
     * @return list<object{table_name: string, definition: string}>
     */
    private function indexesFor(array $tables, array $links): array
    {
        $tables = array_values(array_unique([...$tables, ...array_column($links, 'table')]));
        $indexes = DB::select("SELECT table_record.relname AS table_name, pg_get_indexdef(index_record.indexrelid) AS definition FROM pg_index index_record JOIN pg_class table_record ON table_record.oid = index_record.indrelid JOIN pg_namespace schema_record ON schema_record.oid = table_record.relnamespace WHERE schema_record.nspname = 'public' AND NOT EXISTS (SELECT 1 FROM pg_constraint constraint_record WHERE constraint_record.conindid = index_record.indexrelid)");

        return array_values(array_filter($indexes, fn (object $index): bool => in_array($index->table_name, $tables, true)));
    }

    /**
     * @param  list<object>  $indexes
     */
    private function dropIndexes(array $indexes): void
    {
        foreach ($indexes as $index) {
            DB::statement('DROP INDEX '.$this->identifierFromIndexDefinition($index->definition));
        }
    }

    /**
     * @param  list<object>  $constraints
     */
    private function dropConstraints(array $constraints): void
    {
        usort($constraints, fn (object $left, object $right): int => ($left->type === 'f' ? 0 : 1) <=> ($right->type === 'f' ? 0 : 1));

        foreach ($constraints as $constraint) {
            DB::statement('ALTER TABLE '.$this->table($constraint->table_name).' DROP CONSTRAINT '.$this->identifier($constraint->constraint_name));
        }
    }

    /**
     * @param  list<object>  $constraints
     */
    private function restoreConstraints(array $constraints, bool $reverse): void
    {
        $order = ['p' => 0, 'u' => 1, 'c' => 2, 'f' => 3];
        usort($constraints, fn (object $left, object $right): int => ($order[$left->type] ?? 4) <=> ($order[$right->type] ?? 4));

        foreach ($constraints as $constraint) {
            if (! $reverse && $constraint->type === 'u' && str_ends_with($constraint->constraint_name, self::LEGACY_UNIQUE_SUFFIX)) {
                continue;
            }

            DB::statement('ALTER TABLE '.$this->table($constraint->table_name).' ADD CONSTRAINT '.$this->identifier($constraint->constraint_name).' '.$constraint->definition);
        }
    }

    /**
     * @param  list<object>  $indexes
     */
    private function restoreIndexes(array $indexes): void
    {
        foreach ($indexes as $index) {
            DB::statement($index->definition);
        }
    }

    private function assertQueueIsEmpty(): void
    {
        foreach (['jobs', 'failed_jobs'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("The {$table} table is not empty. Resolve queued work before changing model IDs.");
            }
        }
    }

    private function linkShadowColumn(string $column, string $kind): string
    {
        return '__phase1_'.$kind.'_'.substr($column, 0, 40);
    }

    private function identifierFromIndexDefinition(string $definition): string
    {
        if (! preg_match('/^CREATE (?:UNIQUE )?INDEX ([^ ]+) ON /', $definition, $matches)) {
            throw new RuntimeException('Could not determine an existing PostgreSQL index name.');
        }

        return $matches[1];
    }

    private function identifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function table(string $table): string
    {
        return '"public".'.$this->identifier($table);
    }
};
