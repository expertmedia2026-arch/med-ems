<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Department;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\User;
use App\Services\HospitalRecordSyncService;
use App\Services\PatientSyncPuller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SyncRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_record_endpoint_uses_token_hospital_and_is_idempotent(): void
    {
        $hospital = $this->createHospital('record-sync-test');
        $otherHospital = $this->createHospital('record-sync-other');
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
            'is_global_admin' => false,
        ]);
        $token = $admin->createToken('record-sync-test', ['sync:records'])->plainTextToken;
        $recordId = $this->newRecordId();
        $eventId = (string) Str::uuid();
        $payload = [
            'id' => $recordId,
            'name' => 'Offline ward',
            'description' => null,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'has_ward' => false,
        ];
        $request = [
            'event_id' => $eventId,
            'record_type' => 'departments',
            'operation' => 'upsert',
            'record' => $payload,
        ];

        $this->withToken($token)->postJson('/api/sync/records', $request)->assertOk()->assertJsonPath('data.duplicate', false);
        $this->withToken($token)->postJson('/api/sync/records', $request)->assertOk()->assertJsonPath('data.duplicate', true);

        $this->assertDatabaseHas('departments', [
            'id' => $recordId,
            'hospital_id' => $hospital->id,
            'name' => 'Offline ward',
        ]);
        $this->assertDatabaseMissing('departments', ['hospital_id' => $otherHospital->id, 'id' => $recordId]);
        $this->assertDatabaseCount('hospital_sync_receipts', 1);
    }

    public function test_record_endpoint_rejects_reusing_an_id_owned_by_another_hospital(): void
    {
        $hospital = $this->createHospital('record-sync-tenant-a');
        $owner = $this->createHospital('record-sync-tenant-b');
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
            'is_global_admin' => false,
        ]);
        $token = $admin->createToken('record-sync-tenant-test', ['sync:records'])->plainTextToken;
        $recordId = $this->newRecordId();
        DB::table('departments')->insert([
            'id' => $recordId,
            'hospital_id' => $owner->id,
            'name' => 'Owned elsewhere',
            'description' => null,
            'has_ward' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withToken($token)->postJson('/api/sync/records', [
            'event_id' => (string) Str::uuid(),
            'record_type' => 'departments',
            'operation' => 'upsert',
            'record' => [
                'id' => $recordId,
                'name' => 'Overwrite attempt',
                'description' => null,
                'has_ward' => false,
            ],
        ])->assertConflict();

        $this->assertDatabaseHas('departments', ['id' => $recordId, 'hospital_id' => $owner->id, 'name' => 'Owned elsewhere']);
    }

    public function test_centrally_received_triage_completion_notifies_the_assigned_doctor_once(): void
    {
        $hospital = $this->createHospital('record-sync-triage-notification');
        $department = Department::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'General Medicine',
        ]);
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Doctor,
            'is_active' => true,
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SYNC-TRIAGE-001',
            'first_name' => 'Mina',
            'last_name' => 'Testpatient',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $recordId = $this->newRecordId();
        $eventId = (string) Str::uuid();
        $record = [
            'id' => $recordId,
            'status' => VisitStatus::WaitingDoctor->value,
            'type' => 'consultation',
            'checked_in_at' => now()->toDateTimeString(),
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_emergency' => false,
            'is_brought_in_dead' => false,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'department_id' => $department->id,
        ];
        $sync = app(HospitalRecordSyncService::class);

        $sync->receive($eventId, (string) $hospital->id, 'visits', 'upsert', $record, null, []);
        $sync->receive($eventId, (string) $hospital->id, 'visits', 'upsert', $record, null, []);

        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(1, $doctor->notifications()->where('data->title', 'Patient ready for consultation')->count());
    }

    public function test_sender_keeps_failed_records_visible_for_retry(): void
    {
        $hospital = $this->createHospital('record-sync-failure');
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'sync-test-token',
        ]);
        $recordId = $this->newRecordId();
        DB::table('hospital_sync_outbox')->insert([
            'id' => (string) Str::uuid(),
            'hospital_id' => $hospital->id,
            'record_type' => 'departments',
            'record_id' => $recordId,
            'operation' => 'upsert',
            'payload' => json_encode(['id' => $recordId, 'name' => 'Retry ward'], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://central.example.test/api/sync/records' => Http::response(['message' => 'Central unavailable'], 503)]);

        $this->artisan('hospital:sync-records', ['--limit' => 1])
            ->expectsOutputToContain('Latest sync error: HTTP 503: Central unavailable')
            ->assertFailed();
        $this->assertDatabaseHas('hospital_sync_outbox', [
            'hospital_id' => $hospital->id,
            'status' => 'failed',
            'attempts' => 1,
            'last_error' => 'HTTP 503: Central unavailable',
        ]);
    }

    public function test_unsent_edits_to_one_record_coalesce_without_creating_duplicate_queue_entries(): void
    {
        $hospital = $this->createHospital('record-sync-coalesce');
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
        ]);
        $recordId = $this->newRecordId();
        $first = [
            'id' => $recordId,
            'name' => 'First name',
            'description' => null,
            'has_ward' => false,
        ];
        $second = [...$first, 'name' => 'Latest name'];
        $sync = app(HospitalRecordSyncService::class);

        $sync->recordAttributes('departments', $first, (string) $hospital->id, 'upsert');
        $sync->recordAttributes('departments', $second, (string) $hospital->id, 'upsert');

        $this->assertDatabaseCount('hospital_sync_outbox', 1);
        $queued = DB::table('hospital_sync_outbox')->first();
        $this->assertSame('Latest name', json_decode($queued->payload, true, flags: JSON_THROW_ON_ERROR)['name']);
    }

    public function test_pull_applies_generic_central_change_and_advances_the_shared_cursor(): void
    {
        $hospital = $this->createHospital('record-sync-pull');
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
            'offline.server_url' => 'https://central.example.test',
            'offline.sync_token' => 'sync-test-token',
        ]);
        $recordId = $this->newRecordId();
        $record = [
            'id' => $recordId,
            'name' => 'Central ward',
            'description' => null,
            'has_ward' => false,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ];
        Http::preventStrayRequests();
        Http::fake(['https://central.example.test/api/sync/changes*' => Http::response([
            'success' => true,
            'data' => [
                'changes' => [[
                    'change_id' => 1,
                    'event_id' => (string) Str::uuid(),
                    'record_type' => 'departments',
                    'record_id' => $recordId,
                    'operation' => 'upsert',
                    'payload' => ['record' => $record, 'files' => []],
                ]],
                'has_more' => false,
            ],
        ])]);

        $result = app(PatientSyncPuller::class)->pull();

        $this->assertSame(1, $result['applied']);
        $this->assertDatabaseHas('departments', ['id' => $recordId, 'hospital_id' => $hospital->id, 'name' => 'Central ward']);
        $this->assertDatabaseHas('hospital_sync_states', [
            'hospital_id' => $hospital->id,
            'record_type' => 'departments',
            'record_id' => $recordId,
        ]);
        $this->assertDatabaseHas('patient_sync_pull_cursors', ['hospital_id' => $hospital->id, 'last_change_id' => 1]);
    }

    private function createHospital(string $prefix): Hospital
    {
        return Hospital::query()->create([
            'name' => Str::title(str_replace('-', ' ', $prefix)),
            'slug' => $prefix.'-'.Str::lower(Str::random(6)),
            'is_active' => true,
            'offline_enabled' => true,
        ]);
    }

    private function newRecordId(): string
    {
        return DB::getDriverName() === 'pgsql' ? (string) Str::uuid() : (string) fake()->unique()->numberBetween(100000, 999999999);
    }
}
