<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class HospitalRecordSyncSender
{
    public function __construct(private readonly HospitalRecordSyncService $outbox) {}

    /** @return array{sent:int,failed:int,remaining:int,configured:bool} */
    public function send(int $limit = 50): array
    {
        $hospitalId = (string) config('offline.hospital_id');
        $baseUrl = trim((string) config('offline.server_url'));
        $token = trim((string) config('offline.sync_token'));
        if (! config('offline.is_local_server') || $hospitalId === '' || $baseUrl === '' || $token === '') {
            return ['sent' => 0, 'failed' => 0, 'remaining' => 0, 'configured' => false];
        }

        $sent = 0;
        $failed = 0;
        for ($index = 0; $index < $limit; $index++) {
            $item = $this->outbox->claimNext($hospitalId);
            if (! $item) {
                break;
            }
            try {
                $payload = is_array($item->payload) ? $item->payload : ($item->payload === null ? null : json_decode((string) $item->payload, true, flags: JSON_THROW_ON_ERROR));
                $base = is_array($item->base_payload) ? $item->base_payload : ($item->base_payload === null ? null : json_decode((string) $item->base_payload, true, flags: JSON_THROW_ON_ERROR));
                $files = is_array($item->files) ? $item->files : ($item->files === null ? [] : json_decode((string) $item->files, true, flags: JSON_THROW_ON_ERROR));
                $response = Http::acceptJson()->withToken($token)->timeout((int) config('offline.sync_timeout', 15))
                    ->post(rtrim($baseUrl, '/').'/api/sync/records', [
                        'event_id' => $item->id,
                        'record_type' => $item->record_type,
                        'operation' => $item->operation,
                        'record' => $payload,
                        'base_snapshot' => $base,
                        'files' => $files,
                    ]);
                if (! $response->successful()) {
                    $this->outbox->markFailed((string) $item->id, 'HTTP '.$response->status().': '.(string) ($response->json('message') ?? $response->body()));
                    $failed++;

                    continue;
                }
                $this->outbox->markSent((string) $item->id);
                $sent++;
            } catch (Throwable $exception) {
                $this->outbox->markFailed((string) $item->id, $exception->getMessage());
                $failed++;
            }
        }
        $counts = $this->outbox->counts($hospitalId);

        return ['sent' => $sent, 'failed' => $failed, 'remaining' => $counts['pending'] + $counts['failed'] + $counts['processing'], 'configured' => true];
    }
}
