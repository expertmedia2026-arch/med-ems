<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('hospital:sync-token {hospital : Offline-enabled hospital UUID} {--rotate : Revoke its existing sync token and issue a new one}')]
#[Description('Issue a least-privilege Sanctum token for a hospital sync client')]
class HospitalSyncToken extends Command
{
    public function handle(): int
    {
        $hospitalId = (string) $this->argument('hospital');
        if (! Str::isUuid($hospitalId) && (DB::getDriverName() === 'pgsql' || ! ctype_digit($hospitalId))) {
            $this->error('Provide a valid hospital ID.');

            return self::FAILURE;
        }

        $hospital = Hospital::query()->find($hospitalId);
        if (! $hospital || ! $hospital->offline_enabled) {
            $this->error('The selected hospital must exist and have offline mode enabled.');

            return self::FAILURE;
        }

        $admin = User::withoutGlobalScopes()
            ->where('hospital_id', $hospitalId)
            ->where('role', Role::Admin->value)
            ->where('is_active', true)
            ->first();

        if (! $admin) {
            $this->error('This hospital has no active administrator account for the sync token.');

            return self::FAILURE;
        }

        $tokenName = 'hospital-sync';
        $existingTokens = $admin->tokens()->whereIn('name', [$tokenName, 'hospital-sync-patients']);

        if ($existingTokens->exists() && ! $this->option('rotate')) {
            $this->error('A sync token already exists. Use --rotate only when replacing the token stored on the local server.');

            return self::FAILURE;
        }

        $newToken = DB::transaction(function () use ($admin, $existingTokens, $tokenName) {
            $existingTokens->delete();

            return $admin->createToken($tokenName, ['sync:patients', 'sync:records', 'sync:pull']);
        });

        $this->newLine();
        $this->info('Copy this token into SYNC_TOKEN on the hospital local server. It will not be shown again.');
        $this->line($newToken->plainTextToken);

        return self::SUCCESS;
    }
}
