<?php

namespace App\Console\Commands;

use Database\Seeders\OphthalmologyDemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('hospital:seed-ophthalmology-demo
    {--force : Allow the command to run in production}')]
#[Description('Create the Vision Care ophthalmology clinic and seed its demo workflow')]
class SeedOphthalmologyDemo extends Command
{
    public function handle(OphthalmologyDemoSeeder $seeder): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('This command creates a synthetic hospital and staff accounts. Use --force to run it in production.');

            return self::FAILURE;
        }

        $seeder->setContainer($this->laravel)->setCommand($this);

        try {
            $seeder();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('Hospital: Vision Care Ophthalmology Demo');
        $this->line('Staff logins: admin@visioncare-demo.test, reception@visioncare-demo.test, appointments@visioncare-demo.test, doctor@visioncare-demo.test, surgeon@visioncare-demo.test, optometrist@visioncare-demo.test, nurse@visioncare-demo.test, theatre.nurse@visioncare-demo.test, diagnostics@visioncare-demo.test, accountant@visioncare-demo.test');
        $this->line('Password for all staff: password');
        $this->line('Patients: 20 synthetic clinic records; all registration fees are paid.');

        return self::SUCCESS;
    }
}
