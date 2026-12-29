<?php

namespace App\Observers;

use App\Models\Patient;
use App\Services\PatientSyncChangeLogService;

class PatientSyncChangeObserver
{
    public function __construct(private readonly PatientSyncChangeLogService $changes) {}

    public function updated(Patient $patient): void
    {
        $this->changes->record($patient, 'upsert');
    }

    public function created(Patient $patient): void
    {
        $this->changes->record($patient, 'upsert');
    }

    public function deleted(Patient $patient): void
    {
        $this->changes->record($patient, 'deleted');
    }
}
