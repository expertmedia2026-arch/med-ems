<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SyncPatientRequest;
use App\Services\PatientSyncReceiver;
use Illuminate\Http\JsonResponse;

class SyncPatientController extends Controller
{
    public function store(SyncPatientRequest $request, PatientSyncReceiver $receiver): JsonResponse
    {
        $result = $receiver->receive(
            $request->validated('event_id'),
            $request->user()->hospital_id,
            $request->validated('patient'),
            $request->validated('base_snapshot'),
            $request->validated('files', []),
        );

        return response()->json([
            'accepted' => true,
            'created' => $result['created'],
            'duplicate' => $result['duplicate'],
        ]);
    }
}
