<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Facades\Schema;

trait UsesUuidPrimaryKey
{
    use HasUuids;

    /** @var array<class-string, bool> */
    protected static array $uuidPrimaryKeyState = [];

    public function usesUniqueIds(): bool
    {
        if ($this->getConnection()->getDriverName() !== 'pgsql') {
            return false;
        }

        return static::$uuidPrimaryKeyState[static::class] ??= Schema::hasColumn($this->getTable(), 'legacy_id');
    }
}
