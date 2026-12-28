<?php

namespace App\Console\Commands;

use Database\Seeders\MaternityWorkflowDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Provides an explicit, production-guarded entry point for maternity demo data.
 *
 * Requiring a hospital ID prevents synthetic patients, visits, invoices, and
 * payments from being attached to whichever tenant context happens to exist.
 */
class SeedMaternityWorkflow extends Command
{
    protected $signature = 'maternity:seed-demo
        {--hospital= : ID of the hospital to receive the synthetic maternity cohort}
        {--refresh : Replace only the selected hospital\'s existing maternity demo cohort}
        {--force : Allow the command to run in production}';

    protected $description = 'Seed ten professional maternity workflow cases for one hospital';

    /** Seed only the explicitly selected tenant and return a meaningful shell exit code. */
    public function handle(MaternityWorkflowDemoSeeder $seeder): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('This command creates synthetic clinical and billing records. Use --force to run it in production.');

            return self::FAILURE;
        }

        $hospitalId = (string) $this->option('hospital');
        if ($hospitalId === '' || (! ctype_digit($hospitalId) && ! Str::isUuid($hospitalId))) {
            $this->error('Provide a positive hospital ID or UUID, for example: php artisan maternity:seed-demo --hospital=<hospital-id>');

            return self::FAILURE;
        }
        $hospitalId = ctype_digit($hospitalId) ? (int) $hospitalId : $hospitalId;

        $seeder->hospitalId = $hospitalId;
        $seeder->refreshExisting = (bool) $this->option('refresh');
        $seeder->setContainer($this->laravel)->setCommand($this);

        try {
            $seeder();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
