<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ConsultationType;
use App\Models\Department;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class HospitalTransferCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_and_import_transfers_patient_photo_bytes_and_rejects_old_path_only_exports(): void
    {
        Storage::fake('local');
        $hospital = Hospital::query()->create([
            'name' => 'Photo Transfer Hospital',
            'slug' => 'photo-transfer-hospital',
            'offline_enabled' => false,
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'PHOTO-TRANSFER-001',
            'first_name' => 'Photo',
            'last_name' => 'Transfer',
            'gender' => 'female',
            'date_of_birth' => '1990-01-01',
        ]);
        $photoPath = 'patient-photos/photo-transfer.jpg';
        $photoContents = 'dummy patient photo bytes';
        Storage::disk('local')->put($photoPath, $photoContents);
        $patient->update(['photo_path' => $photoPath]);
        $path = "hospital-transfers/{$hospital->id}-with-photo.json";

        $this->artisan('hospital:export', [
            'hospital' => $hospital->id,
            'path' => $path,
            '--enable-offline' => true,
        ])->assertSuccessful();

        $payload = json_decode(file_get_contents(storage_path("app/{$path}")), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $payload['version']);
        $this->assertSame(
            base64_encode($photoContents),
            $payload['files']['patients'][$patient->id]['photo_path'],
        );

        $oldPath = "hospital-transfers/{$hospital->id}-without-photo-bytes.json";
        $oldPayload = $payload;
        $oldPayload['version'] = 2;
        unset($oldPayload['files']);
        file_put_contents(storage_path("app/{$oldPath}"), json_encode($oldPayload, JSON_THROW_ON_ERROR));
        DB::table('patients')->where('id', $patient->id)->delete();
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
        ]);

        $this->artisan('hospital:import', ['path' => $oldPath])
            ->expectsOutputToContain('older hospital export contains uploaded file paths')
            ->assertFailed();
        $this->assertDatabaseMissing('patients', ['id' => $patient->id]);

        $this->artisan('hospital:import', ['path' => $path])->assertSuccessful();
        Storage::disk('local')->assertExists($photoPath);
        $this->assertSame($photoContents, Storage::disk('local')->get($photoPath));
        unlink(storage_path("app/{$path}"));
        unlink(storage_path("app/{$oldPath}"));
    }

    public function test_export_and_import_round_trip_preserves_staff_roles_and_department_links(): void
    {
        $hospital = Hospital::query()->create([
            'name' => 'Offline Bootstrap Hospital',
            'slug' => 'offline-bootstrap-hospital',
            'offline_enabled' => false,
        ]);
        $department = Department::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'Bootstrap Nursing',
        ]);
        $consultationType = ConsultationType::query()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'name' => 'Bootstrap Consultation',
            'price' => 125.00,
            'is_active' => true,
        ]);
        $staff = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Nurse,
            'email' => 'offline-bootstrap-nurse@example.test',
            'is_global_admin' => false,
        ]);
        $platformAdmin = User::factory()->create([
            'hospital_id' => null,
            'role' => Role::Admin,
            'email' => 'offline-bootstrap-platform@example.test',
            'is_active' => true,
            'is_global_admin' => true,
            'is_platform_super_admin' => true,
        ]);
        $remittanceId = DB::table('platform_remittances')->insertGetId([
            'hospital_id' => $hospital->id,
            'recorded_by' => $platformAdmin->id,
            'amount' => 5000,
            'remitted_at' => '2026-12-01',
            'reference' => 'BOOTSTRAP-REMITTANCE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'OFFLINE-BOOTSTRAP-001',
            'first_name' => 'Existing',
            'last_name' => 'Patient',
            'gender' => 'female',
            'date_of_birth' => '1990-01-01',
        ]);
        $department->update(['hod_id' => $staff->id]);
        HospitalSetting::query()->create([
            'hospital_id' => $hospital->id,
            'name' => $hospital->name,
        ]);
        HospitalModule::query()->create([
            'hospital_id' => $hospital->id,
            'module' => 'laboratory',
            'enabled' => true,
        ]);

        $path = "hospital-transfers/{$hospital->id}.json";
        $this->artisan('hospital:export', [
            'hospital' => $hospital->id,
            'path' => $path,
            '--enable-offline' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('hospitals', ['id' => $hospital->id, 'offline_enabled' => true]);

        $this->assertFileExists(storage_path("app/{$path}"));
        $payload = json_decode(file_get_contents(storage_path("app/{$path}")), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$staff->id], array_column($payload['tables']['users'], 'id'));
        $this->assertSame([$patient->id], array_column($payload['tables']['patients'], 'id'));
        $this->assertNull(collect($payload['tables']['platform_remittances'])->firstWhere('id', $remittanceId)['recorded_by']);

        DB::table('departments')->where('id', $department->id)->update(['hod_id' => null]);
        DB::table('users')->where('id', $staff->id)->delete();
        DB::table('patients')->where('id', $patient->id)->delete();
        DB::table('consultation_types')->where('id', $consultationType->id)->delete();
        DB::table('departments')->where('id', $department->id)->delete();
        DB::table('hospital_settings')->where('hospital_id', $hospital->id)->delete();
        DB::table('hospital_modules')->where('hospital_id', $hospital->id)->delete();
        DB::table('hospitals')->where('id', $hospital->id)->delete();
        DB::table('users')->where('id', $platformAdmin->id)->delete();

        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
        ]);

        $this->artisan('hospital:import', ['path' => $path])->assertSuccessful();
        $this->assertDatabaseHas('users', [
            'id' => $staff->id,
            'hospital_id' => $hospital->id,
            'role' => Role::Nurse->value,
            'department_id' => $department->id,
        ]);
        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'hod_id' => $staff->id,
        ]);
        $this->assertDatabaseHas('consultation_types', [
            'id' => $consultationType->id,
            'department_id' => $department->id,
            'name' => 'Bootstrap Consultation',
        ]);
        $this->assertDatabaseHas('patients', [
            'id' => $patient->id,
            'hospital_id' => $hospital->id,
            'hospital_number' => 'OFFLINE-BOOTSTRAP-001',
        ]);
        $this->assertDatabaseHas('platform_remittances', [
            'id' => $remittanceId,
            'hospital_id' => $hospital->id,
            'recorded_by' => null,
            'reference' => 'BOOTSTRAP-REMITTANCE',
        ]);
        $this->assertDatabaseHas('patient_sync_states', [
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
        ]);

        $this->artisan('hospital:import', ['path' => $path])
            ->expectsOutputToContain('Rows added: 0')
            ->assertSuccessful();

        unlink(storage_path("app/{$path}"));
    }

    public function test_import_rejects_a_different_configured_hospital_before_writing_rows(): void
    {
        $hospitalId = DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : '987654321';
        $path = "hospital-transfers/invalid-{$hospitalId}.json";
        $directory = dirname(storage_path("app/{$path}"));
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents(storage_path("app/{$path}"), json_encode([
            'format' => 'medems-hospital-snapshot',
            'version' => 2,
            'hospital_id' => $hospitalId,
            'tables' => $this->transferTables([
                'hospitals' => [[
                    'id' => $hospitalId,
                    'name' => 'Must Not Import',
                    'slug' => 'must-not-import-'.Str::lower(Str::random(8)),
                ]],
            ]),
        ], JSON_THROW_ON_ERROR));

        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : '987654322',
        ]);

        $this->artisan('hospital:import', ['path' => $path])
            ->expectsOutputToContain('HOSPITAL_ID must match')
            ->assertFailed();

        $this->assertDatabaseMissing('hospitals', ['id' => $hospitalId]);
        unlink(storage_path("app/{$path}"));
    }

    public function test_import_rejects_global_admin_accounts_and_rolls_back_the_hospital_row(): void
    {
        $hospitalId = DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : '987654323';
        $userId = DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : '987654324';
        $path = "hospital-transfers/admin-{$hospitalId}.json";
        $directory = dirname(storage_path("app/{$path}"));
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        file_put_contents(storage_path("app/{$path}"), json_encode([
            'format' => 'medems-hospital-snapshot',
            'version' => 2,
            'hospital_id' => $hospitalId,
            'tables' => $this->transferTables([
                'hospitals' => [[
                    'id' => $hospitalId,
                    'name' => 'Untrusted Hospital Package',
                    'slug' => 'untrusted-hospital-'.Str::lower(Str::random(8)),
                    'is_active' => true,
                    'offline_enabled' => true,
                    'created_at' => now()->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                ]],
                'users' => [[
                    'id' => $userId,
                    'hospital_id' => $hospitalId,
                    'name' => 'Forged Platform Admin',
                    'email' => 'forged-admin@example.test',
                    'role' => Role::Admin->value,
                    'password' => 'not-a-real-password-hash',
                    'is_active' => true,
                    'is_global_admin' => true,
                    'is_platform_super_admin' => true,
                    'created_at' => now()->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                ]],
            ]),
        ], JSON_THROW_ON_ERROR));

        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospitalId,
        ]);

        $this->artisan('hospital:import', ['path' => $path])
            ->expectsOutputToContain('platform administrator account')
            ->assertFailed();

        $this->assertDatabaseMissing('hospitals', ['id' => $hospitalId]);
        $this->assertDatabaseMissing('users', ['id' => $userId]);
        unlink(storage_path("app/{$path}"));
    }

    /** @param array<string, list<array<string, mixed>>> $overrides @return array<string, list<array<string, mixed>>> */
    private function transferTables(array $overrides): array
    {
        $schema = DB::getDriverName() === 'pgsql' ? 'public' : null;
        $tables = ['hospitals' => []];

        foreach (Schema::getTableListing($schema, false) as $table) {
            if ($table !== 'hospitals'
                && ! in_array($table, [
                    'patient_sync_outbox',
                    'patient_sync_receipts',
                    'patient_sync_states',
                    'sync_change_log',
                    'patient_sync_pull_cursors',
                    'patient_sync_conflicts',
                    'hospital_sync_outbox',
                    'hospital_sync_receipts',
                    'hospital_sync_states',
                    'hospital_sync_conflicts',
                    'hospital_patient_number_sequences',
                ], true)
                && Schema::hasColumn($table, 'hospital_id')) {
                $tables[$table] = [];
            }
        }

        foreach ($overrides as $table => $rows) {
            $tables[$table] = $rows;
        }

        return $tables;
    }
}
