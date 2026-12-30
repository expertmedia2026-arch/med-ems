<?php

namespace App\Console\Commands;

use App\Services\HospitalTransferService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('hospital:repair-sequences')]
#[Description('Advance imported legacy ID sequences past existing rows')]
class HospitalRepairSequences extends Command
{
    public function handle(HospitalTransferService $transfer): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->error('This command is only needed for PostgreSQL databases.');

            return self::FAILURE;
        }

        $repaired = $transfer->repairLegacyIdSequences();
        $this->info("Repaired {$repaired} PostgreSQL legacy ID sequence(s).");

        return self::SUCCESS;
    }
}
