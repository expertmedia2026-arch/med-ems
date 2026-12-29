<?php

namespace App\Observers;

use App\Services\HospitalRecordSyncService;
use Illuminate\Database\Eloquent\Model;

class HospitalRecordSyncObserver
{
    public function __construct(private readonly HospitalRecordSyncService $sync) {}

    public function created(Model $model): void
    {
        $this->sync->record($model, 'upsert');
    }

    public function updated(Model $model): void
    {
        $this->sync->record($model, 'upsert');
    }

    public function deleted(Model $model): void
    {
        $this->sync->record($model, 'deleted');
    }

    public function restored(Model $model): void
    {
        $this->sync->record($model, 'upsert');
    }
}
