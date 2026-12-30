<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\User;
use App\Services\PatientSyncPuller;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PatientSyncDownTest extends TestCase
{
    use RefreshDatabase;

    public function test_central_patient_changes_are_logged_only_for_offline_hospitals(): void
    {
        $offlineHospital = $this->createHospital('sync-down-offline', true);
        $onlineHospital = $this->createHospital('sync-down-online', false);
        config(['offline.is_local_server' => false]);
        app(HospitalContext::class)->set($offlineHospital->id);
        $offlinePatient = Patient::query()->create($this->patientAttributes('DOWN-001'));
        app(HospitalContext::class)->set($onlineHospital->id);
        Patient::query()->create($this->patientAttributes('DOWN-002'));

        $this->assertDatabaseHas('sync_change_log', [
            'hospital_id' => $offlineHospital->id,
            'record_type' => 'patient',
            'record_id' => $offlinePatient->id,
            'operation' => 'upsert',
        ]);
        $this->assertDatabaseMissing('sync_change_log', ['hospital_id' => $onlineHospital->id]);

        $offlinePatient->update(['phone' => '08000000000']);
        $offlinePatient->delete();
        $this->assertDatabaseHas('sync_change_log', [
            'hospital_id' => $offlineHospital->id,
            'record_id' => $offlinePatient->id,
            'operation' => 'deleted',
        ]);
    }

    public function test_pull_endpoint_uses_token_tenant_and_returns_changes_after_cursor(): void
    {
        $hospital = $this->createHospital('sync-down-api-a', true);
        $otherHospital = $this->createHospital('sync-down-api-b', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-sync-test', ['sync:patients', 'sync:pull'])->plainTextToken;
        $firstChange = $this->createChange($hospital, 'DOWN-API-001');
        $secondChange = $this->createChange($hospital, 'DOWN-API-002');
        $this->createChange($otherHospital, 'DOWN-API-003');

        $this->withToken($token)
            ->getJson('/api/sync/changes?after='.$firstChange.'&limit=1')
            ->assertOk()
            ->assertJsonPath('data.changes.0.change_id', $secondChange)
            ->assertJsonPath('data.changes.0.payload.first_name', 'Mina')
            ->assertJsonPath('data.has_more', false);
    }

    public function test_pull_endpoint_requires_the_pull_ability(): void
    {
        $hospital = $this->createHospital('sync-down-api-scope', true);
        $admin = $this->createAdmin($hospital);
        $token = $admin->createToken('patient-push-only', ['sync:patients'])->plainTextToken;

        $this->withToken($token)->getJson('/api/sync/changes')->assertForbidden();
    }

    public function test_pull_changes_command_resolves_the_puller_and_succeeds_with_an_empty_page(): void
    {
        $hospital = $this->createHospital('sync-down-command', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'pull-test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/changes*' => Http::response([
                'success' => true,
                'data' => ['changes' => [], 'has_more' => false],
            ]),
        ]);

        $this->artisan('hospital:pull-changes')
            ->expectsOutputToContain('Applied: 0; deleted: 0; conflicts: 0; more available: no.')
            ->assertSuccessful();
    }

    public function test_pull_changes_command_reports_remote_failure_without_an_uncaught_exception(): void
    {
        $hospital = $this->createHospital('sync-down-command-failure', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'pull-test-token',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/changes*' => Http::response([
                'message' => 'Central server unavailable.',
            ], 503),
        ]);

        $this->artisan('hospital:pull-changes')
            ->expectsOutputToContain('Pull failed: HTTP 503: Central server unavailable.')
            ->assertFailed();

        $this->assertDatabaseHas('patient_sync_pull_cursors', [
            'hospital_id' => $hospital->id,
            'last_change_id' => 0,
            'last_error' => 'HTTP 503: Central server unavailable.',
        ]);
    }

    public function test_pull_applies_new_patients_and_records_conflicts_without_overwriting_local_data(): void
    {
        $hospital = $this->createHospital('sync-down-local', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'pull-test-token',
        ]);
        $patientId = $this->newPatientId();
        $firstPayload = $this->syncPatientPayload($patientId, 'DOWN-LOCAL-001', 'Central');
        $secondPayload = $this->syncPatientPayload($patientId, 'DOWN-LOCAL-001', 'Central updated');
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/changes*' => Http::sequence()
                ->push($this->changeResponse(1, $patientId, 'upsert', $firstPayload), 200)
                ->push($this->changeResponse(2, $patientId, 'upsert', $secondPayload), 200),
        ]);

        $puller = app(PatientSyncPuller::class);
        $result = $puller->pull();
        $this->assertSame(1, $result['applied']);
        $this->assertDatabaseHas('patients', ['id' => $patientId, 'hospital_id' => $hospital->id, 'first_name' => 'Central']);
        $this->assertDatabaseCount('patient_sync_outbox', 0);
        $this->assertDatabaseHas('patient_sync_pull_cursors', ['hospital_id' => $hospital->id, 'last_change_id' => 1]);

        DB::table('patients')->where('id', $patientId)->update(['first_name' => 'Local edit']);
        $result = $puller->pull();

        $this->assertSame(1, $result['conflicts']);
        $this->assertDatabaseHas('patients', ['id' => $patientId, 'first_name' => 'Local edit']);
        $this->assertDatabaseHas('patient_sync_conflicts', [
            'hospital_id' => $hospital->id,
            'change_id' => 2,
            'patient_id' => $patientId,
        ]);
        $this->assertDatabaseHas('patient_sync_pull_cursors', ['hospital_id' => $hospital->id, 'last_change_id' => 2]);
    }

    public function test_pull_retries_the_same_page_after_an_interrupted_request(): void
    {
        $hospital = $this->createHospital('sync-down-retry', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'pull-test-token',
        ]);
        $patientId = $this->newPatientId();
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/changes*' => Http::sequence()
                ->push(['message' => 'Connection interrupted.'], 503)
                ->push($this->changeResponse(1, $patientId, 'upsert', $this->syncPatientPayload($patientId, 'DOWN-RETRY-001', 'Mina')), 200),
        ]);

        try {
            app(PatientSyncPuller::class)->pull();
            $this->fail('A failed central request should be reported.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('503', $exception->getMessage());
        }

        $this->assertDatabaseHas('patient_sync_pull_cursors', [
            'hospital_id' => $hospital->id,
            'last_change_id' => 0,
            'last_error' => 'HTTP 503: Connection interrupted.',
        ]);
        $this->assertSame(1, app(PatientSyncPuller::class)->pull()['applied']);
    }

    public function test_pull_applies_a_confirmed_central_patient_deletion(): void
    {
        $hospital = $this->createHospital('sync-down-delete', true);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'pull-test-token',
        ]);
        $patientId = $this->newPatientId();
        $payload = $this->syncPatientPayload($patientId, 'DOWN-DELETE-001', 'Mina');
        Http::preventStrayRequests();
        Http::fake([
            'https://central.example.test/api/sync/changes*' => Http::sequence()
                ->push($this->changeResponse(1, $patientId, 'upsert', $payload), 200)
                ->push($this->changeResponse(2, $patientId, 'deleted', null), 200),
        ]);

        $puller = app(PatientSyncPuller::class);
        $this->assertSame(1, $puller->pull()['applied']);
        $this->assertSame(1, $puller->pull()['deleted']);
        $this->assertDatabaseMissing('patients', ['id' => $patientId, 'hospital_id' => $hospital->id]);
        $this->assertDatabaseMissing('patient_sync_states', ['patient_id' => $patientId]);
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
    private function syncPatientPayload(string $id, string $hospitalNumber, string $firstName): array
    {
        return array_merge($this->patientAttributes($hospitalNumber), [
            'id' => $id,
            'first_name' => $firstName,
            'dob_estimated' => false,
            'is_nhis' => false,
            'identity_status' => 'identified',
        ]);
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed> */
    private function changeResponse(int $changeId, string $patientId, string $operation, ?array $payload): array
    {
        return [
            'success' => true,
            'message' => 'Request completed successfully.',
            'data' => [
                'changes' => [[
                    'change_id' => $changeId,
                    'event_id' => (string) Str::uuid(),
                    'record_type' => 'patient',
                    'record_id' => $patientId,
                    'operation' => $operation,
                    'payload' => $payload,
                ]],
                'next_cursor' => $changeId,
                'has_more' => false,
            ],
            'errors' => null,
        ];
    }

    private function createChange(Hospital $hospital, string $hospitalNumber): int
    {
        $patientId = $this->newPatientId();
        $payload = $this->syncPatientPayload($patientId, $hospitalNumber, 'Mina');

        return (int) DB::table('sync_change_log')->insertGetId([
            'event_id' => (string) Str::uuid(),
            'hospital_id' => $hospital->id,
            'record_type' => 'patient',
            'record_id' => $patientId,
            'operation' => 'upsert',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ], 'change_id');
    }

    private function newPatientId(): string
    {
        return DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : (string) fake()->unique()->numberBetween(100000, 999999999);
    }
}
