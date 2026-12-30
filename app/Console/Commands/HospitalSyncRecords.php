<?php

namespace App\Console\Commands;

use App\Services\HospitalRecordSyncSender;
use App\Services\HospitalRecordSyncService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hospital:sync-records {--limit=50 : Maximum number of record changes to send in this run}')]
#[Description('Send pending hospital record changes to the central server')]
class HospitalSyncRecords extends Command
{
    public function handle(HospitalRecordSyncSender $sender, HospitalRecordSyncService $outbox): int
    {
        $result = $sender->send((int) $this->option('limit'));
        if (! $result['configured']) {
            $this->error('Local server sync configuration is incomplete.');

            return self::FAILURE;
        }
        $this->info("Sent {$result['sent']} record change(s); {$result['failed']} failed; {$result['remaining']} remain in the queue.");

        if ($result['failed'] > 0) {
            $lastError = $outbox->unresolved((string) config('offline.hospital_id'))
                ->first(fn (object $item): bool => filled($item->last_error));

            if ($lastError) {
                $this->error('Latest sync error: '.$lastError->last_error);
            }
        }

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
