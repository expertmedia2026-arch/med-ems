<?php

namespace App\Console\Commands;

use App\Services\HospitalRecordSyncSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hospital:sync-records {--limit=50 : Maximum number of record changes to send in this run}')]
#[Description('Send pending hospital record changes to the central server')]
class HospitalSyncRecords extends Command
{
    public function handle(HospitalRecordSyncSender $sender): int
    {
        $result = $sender->send((int) $this->option('limit'));
        if (! $result['configured']) {
            $this->error('Local server sync configuration is incomplete.');

            return self::FAILURE;
        }
        $this->info("Sent {$result['sent']} record change(s); {$result['failed']} failed; {$result['remaining']} remain in the queue.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
