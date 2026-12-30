<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<array{table: string, column: string}> */
    private const POLYMORPHIC_COLUMNS = [
        ['table' => 'notifications', 'column' => 'notifiable_id'],
        ['table' => 'personal_access_tokens', 'column' => 'tokenable_id'],
        ['table' => 'invoice_items', 'column' => 'billable_id'],
    ];

    public function up(): void
    {
        $this->convertEmptyColumns('uuid', 'bigint');
    }

    public function down(): void
    {
        $this->convertEmptyColumns('bigint', 'uuid');
    }

    private function convertEmptyColumns(string $targetType, string $sourceType): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::POLYMORPHIC_COLUMNS as $column) {
            if (! Schema::hasTable($column['table']) || ! Schema::hasColumn($column['table'], $column['column'])) {
                continue;
            }

            $definition = DB::selectOne(
                'SELECT data_type FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?',
                ['public', $column['table'], $column['column']],
            );

            if ($definition === null || $definition->data_type === $targetType) {
                continue;
            }

            if ($definition->data_type !== $sourceType) {
                throw new RuntimeException("Unexpected type {$definition->data_type} for {$column['table']}.{$column['column']}.");
            }

            if (DB::table($column['table'])->whereNotNull($column['column'])->exists()) {
                throw new RuntimeException("Cannot convert populated {$column['table']}.{$column['column']} without a UUID mapping.");
            }

            DB::statement(sprintf(
                'ALTER TABLE "%s" ALTER COLUMN "%s" TYPE %s USING NULL::%s',
                $column['table'],
                $column['column'],
                $targetType,
                $targetType,
            ));
        }
    }
};
