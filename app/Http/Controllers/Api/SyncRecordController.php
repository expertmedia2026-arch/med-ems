<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\SyncRecordRequest;
use App\Services\HospitalRecordSyncService;
use Illuminate\Http\JsonResponse;

class SyncRecordController extends Controller
{
    public function store(SyncRecordRequest $request, HospitalRecordSyncService $sync): JsonResponse
    {
        $data = $request->validated();
        $result = $sync->receive(
            $data['event_id'],
            (string) $request->user()->hospital_id,
            $data['record_type'],
            $data['operation'],
            $data['record'] ?? null,
            $data['base_snapshot'] ?? null,
            $data['files'] ?? [],
        );

        return response()->json(['accepted' => true, 'duplicate' => $result['duplicate']]);
    }
}
