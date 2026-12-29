<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncChangesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $hospitalId = $request->user()->hospital_id;
        $after = (int) ($validated['after'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 100);

        $changes = DB::table('sync_change_log')
            ->where('hospital_id', $hospitalId)
            ->where('change_id', '>', $after)
            ->orderBy('change_id')
            ->limit($limit + 1)
            ->get();
        $hasMore = $changes->count() > $limit;
        $changes = $changes->take($limit)->values();

        return response()->json([
            'changes' => $changes->map(fn (object $change): array => [
                'change_id' => (int) $change->change_id,
                'event_id' => $change->event_id,
                'record_type' => $change->record_type,
                'record_id' => $change->record_id,
                'operation' => $change->operation,
                'payload' => $change->payload === null
                    ? null
                    : (is_array($change->payload) ? $change->payload : json_decode($change->payload, true, flags: JSON_THROW_ON_ERROR)),
            ])->all(),
            'next_cursor' => $changes->isEmpty() ? $after : (int) $changes->last()->change_id,
            'has_more' => $hasMore,
        ]);
    }
}
