<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\User;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PatientSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_patient_changes_enter_the_outbox_inside_the_patient_transaction(): void
    {
        $hospital = $this->createHospital('offline-outbox-a', true);
        $otherHospital = $this->createHospital('offline-outbox-b', true);
        config(['offline.is_local_server' => true, 'offline.hospital_id' => $hospital->id]);
        app(HospitalContext::class)->set($hospital->id);

        try {
            DB::transaction(function (): void {
                Patient::query()->create($this->patientAttributes('ROLLBACK-001'));
                throw new RuntimeException('Simulated interruption before commit.');
            });
        } catch (RuntimeException) {
        }

        $this->assertDatabaseMissing('patients', ['hospital_number' => 'ROLLBACK-001']);
        $this->assertDatabaseCount('patient_sync_outbox', 0);

        DB::transaction(function (): void {
            Patient::query()->create($this->patientAttributes('OUTBOX-001'));
        });

        $this->assertDatabaseHas('patient_sync_outbox', [
            'hospital_id' => $hospital->id,
            'status' => 'pending',
            'patient_id' => Patient::query()->where('hospital_number', 'OUTBOX-001')->value('id'),
        ]);

        app(HospitalContext::class)->set($otherHospital->id);
        Patient::query()->create($this->patientAttributes('OTHER-001'));

        $this->assertDatabaseCount('patient_sync_outbox', 1);
    }

    public function test_patient_photo_is_queued_with_the_pending_patient_record(): void
    {
        Storage::fake('local');
        $hospital = $this->createHospital('offline-outbox-photo', true);
        config(['offline.is_local_server' => true, 'offline.hospital_id' => $hospital->id]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::query()->create($this->patientAttributes('OUTBOX-PHOTO-001'));
        $photoContents = 'dummy image bytes';
        Storage::disk('local')->put('patient-photos/test.jpg', $photoContents);
        $patient->update(['photo_path' => 'patient-photos/test.jpg']);

        $this->assertDatabaseCount('patient_sync_outbox', 1);
        $outbox = DB::table('patient_sync_outbox')->first();
        $this->assertSame('patient-photos/test.jpg', json_decode($outbox->payload, true)['photo_path']);
        $this->assertSame(base64_encode($photoContents), json_decode($outbox->files, true)['photo_path']);
    }

    public function test_generated_hospital_numbers_advance_atomically_for_the_active_hospital(): void
    {
        $hospital = $this->createHospital('offline-number-sequence', false);
        app(HospitalContext::class)->set($hospital->id);

        $firstNumber = Patient::nextHospitalNumber();
        $secondNumber = Patient::nextHospitalNumber();

        $this->assertNotSame($firstNumber, $secondNumber);
        $this->assertSame((int) substr($firstNumber, -5) + 1, (int) substr($secondNumber, -5));
        $this->assertDatabaseHas('hospital_patient_number_sequences', [
            'hospital_id' => $hospital->id,
            'last_number' => (int) substr($secondNumber, -5),
        ]);
    }

    public function test_sync_endpoint_uses_the_token_hospital_and_is_idempotent(): void
    {
        $hospital = $this->createHospital('offline-sync-a', true);
        $otherHospital = $this->createHospital('offline-sync-b', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-test', ['sync:patients'])->plainTextToken;
        $eventId = (string) Str::uuid();
        $patient = $this->syncPatientPayload('990001');

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => $eventId, 'patient' => $patient])
            ->assertOk()
            ->assertJsonPath('data.accepted', true)
            ->assertJsonPath('data.created', true)
            ->assertJsonPath('data.duplicate', false);

        $this->assertDatabaseHas('patients', [
            'id' => $patient['id'],
            'hospital_id' => $hospital->id,
            'hospital_number' => $patient['hospital_number'],
        ]);
        $this->assertDatabaseMissing('patients', [
            'hospital_id' => $otherHospital->id,
            'hospital_number' => $patient['hospital_number'],
        ]);

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => $eventId, 'patient' => $patient])
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $updatedPatient = $patient;
        $updatedPatient['first_name'] = 'Updated';
        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => (string) Str::uuid(), 'patient' => $updatedPatient])
            ->assertOk()
            ->assertJsonPath('data.created', false);

        $otherPatientId = $this->localPatientId('990099');
        DB::table('patients')->insert([
            'id' => $otherPatientId,
            'hospital_id' => $otherHospital->id,
            'hospital_number' => 'OTHER-TENANT-001',
            'first_name' => 'Private',
            'last_name' => 'Patient',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $crossTenantPayload = $this->syncPatientPayload((string) $otherPatientId);
        $crossTenantPayload['hospital_number'] = 'OTHER-TENANT-001';

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => (string) Str::uuid(), 'patient' => $crossTenantPayload])
            ->assertStatus(409);

        $this->assertDatabaseHas('patients', [
            'id' => $patient['id'],
            'first_name' => 'Updated',
            'hospital_id' => $hospital->id,
        ]);
        $this->assertDatabaseHas('patients', [
            'id' => $otherPatientId,
            'first_name' => 'Private',
            'hospital_id' => $otherHospital->id,
        ]);

        $this->assertDatabaseCount('patient_sync_receipts', 2);
        $this->assertDatabaseCount('patients', 2);
    }

    public function test_patient_sync_transfers_the_photo_to_the_central_private_storage(): void
    {
        Storage::fake('local');
        $hospital = $this->createHospital('offline-sync-photo', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-photo-test', ['sync:patients'])->plainTextToken;
        $patient = $this->syncPatientPayload('990010');
        $patient['photo_path'] = 'patient-photos/test-photo.jpg';
        $contents = 'dummy patient image bytes';

        $response = $this->withToken($token)
            ->postJson('/api/sync/patients', [
                'event_id' => (string) Str::uuid(),
                'patient' => $patient,
                'files' => ['photo_path' => base64_encode($contents)],
            ]);
        $this->assertSame(200, $response->status(), $response->getContent());

        $this->assertDatabaseHas('patients', [
            'id' => $patient['id'],
            'hospital_id' => $hospital->id,
            'photo_path' => 'patient-photos/test-photo.jpg',
        ]);
        Storage::disk('local')->assertExists('patient-photos/test-photo.jpg');
        $this->assertSame($contents, Storage::disk('local')->get('patient-photos/test-photo.jpg'));
    }

    public function test_sync_conflict_does_not_overwrite_a_patient_changed_on_the_central_server(): void
    {
        $hospital = $this->createHospital('offline-sync-conflict', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-test', ['sync:patients'])->plainTextToken;
        $patient = $this->syncPatientPayload('990005');

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => (string) Str::uuid(), 'patient' => $patient])
            ->assertOk();

        DB::table('patients')->where('id', $patient['id'])->update(['first_name' => 'Central edit']);
        $updatedPatient = $patient;
        $updatedPatient['first_name'] = 'Local edit';
        $eventId = (string) Str::uuid();

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => $eventId, 'patient' => $updatedPatient])
            ->assertStatus(409);

        $this->assertDatabaseHas('patients', [
            'id' => $patient['id'],
            'hospital_id' => $hospital->id,
            'first_name' => 'Central edit',
        ]);
        $this->assertDatabaseMissing('patient_sync_receipts', ['id' => $eventId]);
    }

    public function test_sync_after_downloading_a_central_change_uses_the_confirmed_baseline(): void
    {
        $hospital = $this->createHospital('offline-sync-refreshed-baseline', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-test', ['sync:patients'])->plainTextToken;
        $patient = $this->syncPatientPayload('990007');

        $this->withToken($token)
            ->postJson('/api/sync/patients', ['event_id' => (string) Str::uuid(), 'patient' => $patient])
            ->assertOk();

        DB::table('patients')->where('id', $patient['id'])->update(['first_name' => 'Central']);
        $baseSnapshot = $patient;
        $baseSnapshot['first_name'] = 'Central';
        $localUpdate = $baseSnapshot;
        $localUpdate['phone'] = '08012345678';

        $this->withToken($token)
            ->postJson('/api/sync/patients', [
                'event_id' => (string) Str::uuid(),
                'patient' => $localUpdate,
                'base_snapshot' => $baseSnapshot,
            ])
            ->assertOk()
            ->assertJsonPath('data.created', false);

        $this->assertDatabaseHas('patients', [
            'id' => $patient['id'],
            'hospital_id' => $hospital->id,
            'first_name' => 'Central',
            'phone' => '08012345678',
        ]);
    }

    public function test_sync_endpoint_requires_a_personal_token_and_rejects_payload_tenant_ids(): void
    {
        $hospital = $this->createHospital('offline-sync-auth', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-test', ['sync:patients'])->plainTextToken;

        $this->postJson('/api/sync/patients', [])->assertUnauthorized();

        $this->withToken($token)
            ->postJson('/api/sync/patients', [
                'event_id' => (string) Str::uuid(),
                'patient' => $this->syncPatientPayload('990002') + ['hospital_id' => 'another-hospital'],
            ])
            ->assertUnprocessable();

        $this->assertDatabaseCount('patients', 0);
        $this->assertDatabaseCount('patient_sync_receipts', 0);
    }

    public function test_sync_endpoint_rejects_a_token_owned_by_a_non_admin(): void
    {
        $hospital = $this->createHospital('offline-sync-wrong-role', true);
        $receptionist = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Receptionist,
            'is_active' => true,
        ]);
        $token = $receptionist->createToken('wrong-role', ['sync:patients'])->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/sync/patients', [
                'event_id' => (string) Str::uuid(),
                'patient' => $this->syncPatientPayload('990006'),
            ])
            ->assertForbidden();
    }

    public function test_sender_retains_failed_items_and_retries_them_after_backoff(): void
    {
        $hospital = $this->createHospital('offline-sender', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'test-sync-token',
        ]);
        app(HospitalContext::class)->set($hospital->id);
        DB::transaction(fn () => Patient::query()->create($this->patientAttributes('SENDER-001')));
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/patients' => Http::sequence()
                ->push(['message' => 'Central server unavailable.'], 503)
                ->push(['accepted' => true], 200),
        ]);

        $this->artisan('hospital:sync-patients', ['--limit' => 1])
            ->expectsOutputToContain('Latest sync error: HTTP 503: Central server unavailable.')
            ->assertFailed();

        $outbox = DB::table('patient_sync_outbox')->first();
        $this->assertSame('failed', $outbox->status);
        $this->assertSame(1, (int) $outbox->attempts);
        $this->assertStringContainsString('503', $outbox->last_error);

        $this->travel(2)->minutes();
        $this->artisan('hospital:sync-patients', ['--limit' => 1])->assertSuccessful();

        $this->assertDatabaseHas('patient_sync_outbox', [
            'id' => $outbox->id,
            'status' => 'sent',
            'attempts' => 1,
            'last_error' => null,
        ]);
    }

    public function test_online_server_refuses_writes_to_an_offline_enabled_hospital(): void
    {
        $hospital = $this->createHospital('offline-readonly', true);
        $admin = $this->createAdmin($hospital);
        config(['offline.is_local_server' => false]);
        $token = $admin->createToken('hospital-staff-test')->plainTextToken;

        $this->withToken($token)
            ->postJson('/api/v1/staff/patients', $this->patientAttributes('READONLY-001'))
            ->assertStatus(409);

        $this->assertDatabaseMissing('patients', ['hospital_number' => 'READONLY-001']);
    }

    public function test_local_hospital_admin_can_see_failed_sync_items(): void
    {
        $hospital = $this->createHospital('offline-status-page', true);
        $admin = $this->createAdmin($hospital);
        config(['offline.is_local_server' => true, 'offline.hospital_id' => $hospital->id]);
        DB::table('patient_sync_outbox')->insert([
            'id' => (string) Str::uuid(),
            'hospital_id' => $hospital->id,
            'patient_id' => $this->localPatientId('990003'),
            'payload' => json_encode(['id' => $this->localPatientId('990003')], JSON_THROW_ON_ERROR),
            'status' => 'failed',
            'attempts' => 2,
            'last_error' => 'Network connection timed out.',
            'next_attempt_at' => now()->addMinutes(4),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conflictId = (string) Str::uuid();
        DB::table('patient_sync_conflicts')->insert([
            'id' => $conflictId,
            'hospital_id' => $hospital->id,
            'change_id' => 10,
            'event_id' => (string) Str::uuid(),
            'patient_id' => $this->localPatientId('990008'),
            'operation' => 'upsert',
            'payload' => json_encode(['first_name' => 'Central'], JSON_THROW_ON_ERROR),
            'message' => 'Review both patient records.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('sync.outbox'))
            ->assertOk()
            ->assertSee('Offline sync status')
            ->assertSee('Network connection timed out.')
            ->assertSee('Review both patient records.')
            ->assertSee('Failed');

        $this->actingAs($admin)
            ->post(route('sync.conflicts.resolve', $conflictId))
            ->assertRedirect(route('sync.outbox'));
        $this->assertNotNull(DB::table('patient_sync_conflicts')->where('id', $conflictId)->value('resolved_at'));
    }

    private function createHospital(string $slug, bool $offlineEnabled): Hospital
    {
        return Hospital::query()->create([
            'name' => Str::headline($slug),
            'slug' => $slug,
            'is_active' => true,
            'offline_enabled' => $offlineEnabled,
        ]);
    }

    private function createAdmin(Hospital $hospital): User
    {
        return User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
            'is_global_admin' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function patientAttributes(string $hospitalNumber): array
    {
        return [
            'hospital_number' => $hospitalNumber,
            'first_name' => 'Mina',
            'last_name' => 'Testpatient',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ];
    }

    /** @return array<string, mixed> */
    private function syncPatientPayload(string $id): array
    {
        return $this->patientAttributes('SYNC-'.$id) + [
            'id' => $id,
            'dob_estimated' => false,
            'is_nhis' => false,
            'identity_status' => 'identified',
            'photo_path' => null,
        ];
    }

    private function localPatientId(string $fallback): string
    {
        return DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : $fallback;
    }
}
