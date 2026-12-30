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
        $this->info("Sent {$result['sent']} record change(s); {$result['failed']} failed; {$result['conflict']} conflict(s) need manual review; {$result['remaining']} remain in the queue.");

        if ($result['remaining'] > 0) {
            $unresolved = $outbox->unresolved((string) config('offline.hospital_id'));

            foreach ($unresolved->take(5) as $item) {
                $this->line("Queued {$item->record_type} record {$item->record_id}: {$item->status}; attempts: {$item->attempts}.");

                if (filled($item->last_error)) {
                    $this->line('Latest sync error: '.$item->last_error);
                }

                if ($item->next_attempt_at) {
                    $this->line('Next retry at: '.$item->next_attempt_at);
                } elseif (! filled($item->last_error)) {
                    $this->line('Waiting for the sender to retry this item.');
                }
            }
        }

        return $result['failed'] > 0 || $result['new_conflicts'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
