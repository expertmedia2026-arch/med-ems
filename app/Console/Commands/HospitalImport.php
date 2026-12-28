<?php

namespace App\Console\Commands;

use App\Services\HospitalTransferService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

#[Signature('hospital:import {path : Relative JSON path under storage/app}')]
#[Description('Import one hospital bootstrap file into its configured local server')]
class HospitalImport extends Command
{
    public function handle(HospitalTransferService $transfers): int
    {
        try {
            $result = $transfers->import((string) $this->argument('path'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Hospital import failed and was rolled back. Check the Laravel log and confirm that this database has the current migrations.');

            return self::FAILURE;
        }

        $this->info("Hospital {$result['hospital_id']} import completed.");
        $this->line("Rows added: {$result['inserted']}");
        $this->line("Rows already present and unchanged: {$result['unchanged']}");

        return self::SUCCESS;
    }
}
