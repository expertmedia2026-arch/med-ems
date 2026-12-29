<?php

namespace App\Http\Controllers;

use App\Services\PatientSyncOutboxService;
use Illuminate\View\View;

class HospitalSyncController extends Controller
{
    public function index(PatientSyncOutboxService $outbox): View
    {
        abort_unless(config('offline.is_local_server'), 404);

        $hospitalId = (string) config('offline.hospital_id');

        return view('sync.outbox', [
            'counts' => $outbox->counts($hospitalId),
            'items' => $outbox->unresolved($hospitalId),
        ]);
    }
}
