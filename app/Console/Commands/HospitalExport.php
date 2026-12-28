<?php

namespace App\Console\Commands;

use App\Services\HospitalTransferService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

#[Signature('hospital:export {hospital : Hospital UUID to export} {path : Relative JSON path under storage/app, for example hospital-transfers/hospital.json} {--enable-offline : Mark the selected hospital as opted in before export}')]
#[Description('Export one offline-enabled hospital bootstrap configuration and staff accounts')]
class HospitalExport extends Command
{
    public function handle(HospitalTransferService $transfers): int
    {
        $hospitalId = (string) $this->argument('hospital');

        if (! Str::isUuid($hospitalId) && (DB::getDriverName() === 'pgsql' || ! ctype_digit($hospitalId))) {
            $this->error('Provide a valid hospital UUID.');

            return self::FAILURE;
        }

        try {
            $result = $transfers->export(
                $hospitalId,
                (string) $this->argument('path'),
                (bool) $this->option('enable-offline'),
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Hospital export failed. Check the Laravel log and verify the destination directory is writable.');

            return self::FAILURE;
        }

        $this->info("Hospital {$result['hospital_id']} exported to storage/app/{$this->argument('path')}.");
        foreach ($result['row_counts'] as $table => $count) {
            $this->line("{$table}: {$count}");
        }

        return self::SUCCESS;
    }
}
