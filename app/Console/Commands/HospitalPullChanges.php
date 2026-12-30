<?php

namespace App\Console\Commands;

use App\Services\PatientSyncPuller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('hospital:pull-changes {--limit=100 : Maximum number of patient changes to apply in this run}')]
#[Description('Pull patient changes from the central server for this offline hospital')]
class HospitalPullChanges extends Command
{
    public function handle(PatientSyncPuller $puller): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The --limit value must be between 1 and 1000.');

            return self::FAILURE;
        }

        try {
            $result = $puller->pull($limit);
        } catch (Throwable $exception) {
            $this->error('Pull failed: '.$exception->getMessage());

            return self::FAILURE;
        }
        if (! $result['configured']) {
            $this->error('Set IS_LOCAL_SERVER, HOSPITAL_ID, SYNC_SERVER_URL, and SYNC_TOKEN before pulling changes.');

            return self::FAILURE;
        }

        $this->info("Applied: {$result['applied']}; deleted: {$result['deleted']}; conflicts: {$result['conflicts']}; more available: ".($result['remaining'] ? 'yes' : 'no').'.');

        return $result['conflicts'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
