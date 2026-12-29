<?php

namespace App\Observers;

use App\Models\Patient;
use App\Services\PatientSyncOutboxService;

class PatientSyncObserver
{
    public function __construct(private readonly PatientSyncOutboxService $outbox) {}

    public function created(Patient $patient): void
    {
        $this->outbox->record($patient);
    }

    public function updated(Patient $patient): void
    {
        $this->outbox->record($patient);
    }
}
