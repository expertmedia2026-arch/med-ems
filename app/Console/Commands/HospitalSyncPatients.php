<?php

namespace App\Console\Commands;

use App\Services\PatientSyncSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('hospital:sync-patients {--limit=50 : Maximum number of patient changes to send in this run}')]
#[Description('Send pending patient changes from the configured local hospital to the central server')]
class HospitalSyncPatients extends Command
{
    public function handle(PatientSyncSender $sender): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            $this->error('The --limit value must be between 1 and 500.');

            return self::FAILURE;
        }

        $result = $sender->send($limit);
        if (! $result['configured']) {
            $this->error('Set IS_LOCAL_SERVER, HOSPITAL_ID, SYNC_SERVER_URL, and SYNC_TOKEN before sending patient changes.');

            return self::FAILURE;
        }

        $this->info("Sent: {$result['sent']}; failed this run: {$result['failed']}; remaining: {$result['remaining']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
