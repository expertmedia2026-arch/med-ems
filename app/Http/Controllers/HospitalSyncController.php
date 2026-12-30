<?php

namespace App\Http\Controllers;

use App\Services\HospitalRecordSyncService;
use App\Services\PatientSyncOutboxService;
use App\Services\PatientSyncPuller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class HospitalSyncController extends Controller
{
    public function index(PatientSyncOutboxService $outbox, PatientSyncPuller $puller, HospitalRecordSyncService $records): View
    {
        abort_unless(config('offline.is_local_server'), 404);

        $hospitalId = (string) config('offline.hospital_id');
        $patientCounts = $outbox->counts($hospitalId);
        $recordCounts = $records->counts($hospitalId);
        $counts = [];
        foreach (['pending', 'failed', 'processing', 'conflict', 'sent'] as $status) {
            $counts[$status] = ($patientCounts[$status] ?? 0) + ($recordCounts[$status] ?? 0);
        }
        $recordItems = $records->unresolved($hospitalId);

        return view('sync.outbox', [
            'counts' => $counts,
            'items' => $outbox->unresolved($hospitalId),
            'conflicts' => $puller->unresolvedConflicts($hospitalId),
            'pullCursor' => DB::table('patient_sync_pull_cursors')->where('hospital_id', $hospitalId)->first(),
            'recordCounts' => $recordCounts,
            'recordItems' => $recordItems,
            'recordQueueConflicts' => $recordItems->where('status', 'conflict')->values(),
            'recordConflicts' => $records->unresolvedConflicts($hospitalId),
        ]);
    }

    public function resolveConflict(string $conflict, PatientSyncPuller $puller, HospitalRecordSyncService $records): RedirectResponse
    {
        abort_unless(config('offline.is_local_server') && Str::isUuid($conflict), 404);
        $hospitalId = (string) config('offline.hospital_id');
        $resolved = $records->markConflictReviewed($hospitalId, $conflict)
            || $puller->markConflictReviewed($hospitalId, $conflict);
        abort_unless($resolved, 404);

        return redirect()->route('sync.outbox')->with('success', 'Conflict marked reviewed. Confirm the patient records were reconciled before continuing.');
    }
}
