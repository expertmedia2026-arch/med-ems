<?php

namespace App\Console\Commands;

use Database\Seeders\OphthalmologyDemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('hospital:seed-ophthalmology-demo
    {--force : Allow the command to run in production}')]
#[Description('Create a standalone ophthalmology demo hospital with staff and service charges')]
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
        $this->line('Hospital admin: admin@visioncare-demo.test');
        $this->line('Doctor: doctor@visioncare-demo.test');
        $this->line('Receptionist: reception@visioncare-demo.test');
        $this->line('Nurse: nurse@visioncare-demo.test');
        $this->line('Accountant: accountant@visioncare-demo.test');
        $this->line('Password for all staff: password');

        return self::SUCCESS;
    }
}
