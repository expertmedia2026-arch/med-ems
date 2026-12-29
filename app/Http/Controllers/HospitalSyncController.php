<?php

namespace App\Http\Controllers;

use App\Services\PatientSyncOutboxService;
use App\Services\PatientSyncPuller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class HospitalSyncController extends Controller
{
    public function index(PatientSyncOutboxService $outbox, PatientSyncPuller $puller): View
    {
        abort_unless(config('offline.is_local_server'), 404);

        $hospitalId = (string) config('offline.hospital_id');

        return view('sync.outbox', [
            'counts' => $outbox->counts($hospitalId),
            'items' => $outbox->unresolved($hospitalId),
            'conflicts' => $puller->unresolvedConflicts($hospitalId),
            'pullCursor' => DB::table('patient_sync_pull_cursors')->where('hospital_id', $hospitalId)->first(),
        ]);
    }

    public function resolveConflict(string $conflict, PatientSyncPuller $puller): RedirectResponse
    {
        abort_unless(config('offline.is_local_server') && Str::isUuid($conflict), 404);
        $resolved = $puller->markConflictReviewed((string) config('offline.hospital_id'), $conflict);
        abort_unless($resolved, 404);

        return redirect()->route('sync.outbox')->with('success', 'Conflict marked reviewed. Confirm the patient records were reconciled before continuing.');
    }
}
