<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

class PatientSyncSender
{
    public function __construct(private readonly PatientSyncOutboxService $outbox) {}

    /** @return array{sent: int, failed: int, remaining: int, configured: bool} */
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
            $outbox = $this->outbox->claimNext($hospitalId);
            if (! $outbox) {
                break;
            }

            try {
                $payload = is_array($outbox->payload)
                    ? $outbox->payload
                    : json_decode((string) $outbox->payload, true, flags: JSON_THROW_ON_ERROR);

                $response = Http::acceptJson()
                    ->withToken($token)
                    ->timeout((int) config('offline.sync_timeout', 15))
                    ->post(rtrim($baseUrl, '/').'/api/sync/patients', [
                        'event_id' => $outbox->id,
                        'patient' => $payload,
                        'files' => $outbox->files === null
                            ? []
                            : (is_array($outbox->files)
                                ? $outbox->files
                                : json_decode((string) $outbox->files, true, flags: JSON_THROW_ON_ERROR)),
                        'base_snapshot' => $outbox->base_payload === null
                            ? null
                            : (is_array($outbox->base_payload)
                                ? $outbox->base_payload
                                : json_decode((string) $outbox->base_payload, true, flags: JSON_THROW_ON_ERROR)),
                    ]);

                if (! $response->successful()) {
                    $this->outbox->markFailed(
                        (string) $outbox->id,
                        'HTTP '.$response->status().': '.(string) ($response->json('message') ?? $response->body()),
                    );
                    $failed++;

                    continue;
                }

                $this->outbox->markSent((string) $outbox->id);
                $sent++;
            } catch (Throwable $exception) {
                $this->outbox->markFailed((string) $outbox->id, $exception->getMessage());
                $failed++;
            }
        }

        $counts = $this->outbox->counts($hospitalId);

        return [
            'sent' => $sent,
            'failed' => $failed,
            'remaining' => $counts['pending'] + $counts['failed'] + $counts['processing'],
            'configured' => true,
        ];
    }
}
