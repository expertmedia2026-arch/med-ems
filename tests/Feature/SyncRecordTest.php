<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Department;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Notifications\HospitalActionNotification;
use App\Services\BillingOperationsService;
use App\Services\HospitalRecordSyncService;
use App\Services\PatientSyncPuller;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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

    public function test_centrally_received_check_in_notifies_the_assigned_department_nurse_once(): void
    {
        $hospital = $this->createHospital('record-sync-check-in-notification');
        $department = Department::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'General Medicine',
        ]);
        $nurse = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Nurse,
            'is_active' => true,
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SYNC-CHECKIN-001',
            'first_name' => 'Ada',
            'last_name' => 'Nursequeue',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $recordId = $this->newRecordId();
        $eventId = (string) Str::uuid();
        $record = [
            'id' => $recordId,
            'status' => VisitStatus::WaitingTriage->value,
            'type' => 'consultation',
            'checked_in_at' => now()->toDateTimeString(),
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
            'is_emergency' => false,
            'is_brought_in_dead' => false,
            'patient_id' => $patient->id,
            'department_id' => $department->id,
        ];
        $sync = app(HospitalRecordSyncService::class);

        $sync->receive($eventId, (string) $hospital->id, 'visits', 'upsert', $record, null, []);
        $sync->receive($eventId, (string) $hospital->id, 'visits', 'upsert', $record, null, []);

        $this->assertSame(1, $nurse->notifications()->where('data->title', 'New patient check-in')->count());
    }

    public function test_centrally_received_new_charge_notifies_billing_staff_once(): void
    {
        Notification::fake();
        $hospital = $this->createHospital('record-sync-billing-notification');
        $admin = User::factory()->create(['hospital_id' => $hospital->id, 'role' => Role::Admin, 'is_active' => true]);
        $accountant = User::factory()->create(['hospital_id' => $hospital->id, 'role' => Role::Accountant, 'is_active' => true]);
        $receptionist = User::factory()->create(['hospital_id' => $hospital->id, 'role' => Role::Receptionist, 'is_active' => true]);
        $otherHospital = $this->createHospital('record-sync-billing-other-tenant');
        $otherAdmin = User::factory()->create(['hospital_id' => $otherHospital->id, 'role' => Role::Admin, 'is_active' => true]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SYNC-BILL-001',
            'first_name' => 'Amina',
            'last_name' => 'Billpatient',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $visit = Visit::query()->create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'status' => VisitStatus::InConsultation,
            'checked_in_at' => now(),
        ]);
        $invoice = Invoice::query()->create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'visit_id' => $visit->id,
        ]);
        $itemId = $this->newRecordId();
        $eventId = (string) Str::uuid();
        $record = [
            'id' => $itemId,
            'invoice_id' => $invoice->id,
            'category' => 'drug',
            'description' => 'Private drug detail is not exposed',
            'quantity' => 1,
            'unit_price' => '500.00',
            'total' => '500.00',
            'billable_type' => null,
            'billable_id' => null,
            'payment_id' => null,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ];
        $sync = app(HospitalRecordSyncService::class);

        $sync->receive($eventId, (string) $hospital->id, 'invoice_items', 'upsert', $record, null, []);
        $duplicate = $sync->receive($eventId, (string) $hospital->id, 'invoice_items', 'upsert', $record, null, []);

        $this->assertTrue($duplicate['duplicate']);
        Notification::assertSentToTimes($admin, HospitalActionNotification::class, 1);
        Notification::assertSentToTimes($accountant, HospitalActionNotification::class, 1);
        Notification::assertSentToTimes($receptionist, HospitalActionNotification::class, 1);
        Notification::assertNotSentTo($otherAdmin, HospitalActionNotification::class);
        $notification = Notification::sent($admin, HospitalActionNotification::class)->first();
        $this->assertSame('New charge awaiting payment', $notification->toDatabase($admin)['title']);
        $this->assertStringContainsString('Drug charge for Amina Billpatient', $notification->toDatabase($admin)['message']);
    }

    public function test_central_vitals_recognizes_outpatient_department_names_only_when_enabled(): void
    {
        $hospital = $this->createHospital('central-vitals-department-labels');
        DB::table('hospital_modules')->insert([
            'hospital_id' => $hospital->id,
            'module' => 'central_vitals',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $department = Department::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'Urology Outpatient Clinic',
        ]);
        $nurse = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Nurse,
            'is_active' => true,
        ]);

        $this->assertTrue($nurse->isCentralVitalsNurse());

        $department->update(['name' => 'General Medicine']);
        $this->assertFalse($nurse->refresh()->isCentralVitalsNurse());

        $department->update(['name' => 'Out Patient Department']);
        $this->assertTrue($nurse->refresh()->isCentralVitalsNurse());

        DB::table('hospital_modules')->where('hospital_id', $hospital->id)
            ->where('module', 'central_vitals')->update(['enabled' => false]);
        $this->assertFalse($nurse->refresh()->isCentralVitalsNurse());
    }

    public function test_centrally_received_payment_notifies_the_patient_portal_account_once(): void
    {
        $hospital = $this->createHospital('record-sync-payment-notification');
        DB::table('hospital_modules')->insert([
            'hospital_id' => $hospital->id,
            'module' => 'patient_portal',
            'enabled' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SYNC-PAYMENT-001',
            'first_name' => 'Mina',
            'last_name' => 'Paymentnotice',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $patientUser = User::factory()->create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'role' => Role::Patient,
            'is_active' => true,
        ]);
        $cashier = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Cashier,
            'is_active' => true,
        ]);
        $invoiceId = $this->newRecordId();
        $paymentId = $this->newRecordId();
        $eventId = (string) Str::uuid();
        DB::table('invoices')->insert([
            'id' => $invoiceId,
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'invoice_number' => 'SYNC-PAYMENT-INV-001',
            'total' => 2500,
            'amount_paid' => 0,
            'status' => 'unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $record = [
            'id' => $paymentId,
            'amount' => 2500,
            'method' => 'cash',
            'reference' => null,
            'receipt_number' => 'RCP-SYNC-001',
            'invoice_id' => $invoiceId,
            'received_by' => $cashier->id,
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ];
        $sync = app(HospitalRecordSyncService::class);

        $sync->receive($eventId, (string) $hospital->id, 'payments', 'upsert', $record, null, []);
        $sync->receive($eventId, (string) $hospital->id, 'payments', 'upsert', $record, null, []);

        $this->assertSame(1, $patientUser->notifications()->where('data->title', 'Payment received')->count());
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'hospital_id' => $hospital->id]);
    }

    public function test_local_payment_queues_paid_invoice_items_for_central_sync(): void
    {
        $hospital = $this->createHospital('record-sync-paid-invoice-item');
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => $hospital->id,
        ]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SYNC-ITEM-001',
            'first_name' => 'Bola',
            'last_name' => 'Paiditem',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $cashier = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Cashier,
            'is_active' => true,
        ]);
        $invoice = Invoice::query()->create(['patient_id' => $patient->id]);
        $item = $invoice->items()->create([
            'category' => 'consultation',
            'description' => 'Consultation',
            'quantity' => 1,
            'unit_price' => 2500,
        ]);

        $payment = app(BillingOperationsService::class)->recordPayment($invoice, [
            'item_ids' => [$item->id],
            'method' => 'cash',
        ], $cashier->id);

        $queuedItem = DB::table('hospital_sync_outbox')
            ->where('hospital_id', $hospital->id)
            ->where('record_type', 'invoice_items')
            ->where('record_id', $item->id)
            ->first();

        $this->assertNotNull($payment);
        $this->assertNotNull($queuedItem);
        $this->assertSame($payment->id, json_decode($queuedItem->payload, true, flags: JSON_THROW_ON_ERROR)['payment_id']);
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

    public function test_sync_records_command_explains_why_a_failed_item_is_still_queued(): void
    {
        $hospital = $this->createHospital('record-sync-deferred-retry');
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
            'payload' => json_encode(['id' => $recordId, 'name' => 'Deferred ward'], JSON_THROW_ON_ERROR),
            'status' => 'failed',
            'attempts' => 1,
            'next_attempt_at' => now()->addMinutes(2),
            'last_error' => 'HTTP 503: Central unavailable',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::preventStrayRequests();

        $this->artisan('hospital:sync-records')
            ->expectsOutputToContain('0 failed; 0 conflict(s) need manual review; 1 remain in the queue.')
            ->expectsOutputToContain("Queued departments record {$recordId}: failed; attempts: 1.")
            ->expectsOutputToContain('Latest sync error: HTTP 503: Central unavailable')
            ->expectsOutputToContain('Next retry at:')
            ->assertSuccessful();
    }

    public function test_existing_http_conflict_is_parked_for_manual_review_instead_of_retried(): void
    {
        $hospital = $this->createHospital('record-sync-park-conflict');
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
            'record_type' => 'invoices',
            'record_id' => $recordId,
            'operation' => 'upsert',
            'payload' => json_encode(['id' => $recordId], JSON_THROW_ON_ERROR),
            'status' => 'failed',
            'attempts' => 6,
            'next_attempt_at' => now()->addHour(),
            'last_error' => 'HTTP 409: The central record changed since the local copy last synchronized.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::preventStrayRequests();

        $this->artisan('hospital:sync-records')
            ->expectsOutputToContain('0 failed; 1 conflict(s) need manual review; 1 remain in the queue.')
            ->expectsOutputToContain("Queued invoices record {$recordId}: conflict; attempts: 6.")
            ->expectsOutputToContain('HTTP 409: The central record changed since the local copy last synchronized.')
            ->assertFailed();

        $this->assertDatabaseHas('hospital_sync_outbox', [
            'hospital_id' => $hospital->id,
            'record_type' => 'invoices',
            'record_id' => $recordId,
            'status' => 'conflict',
            'attempts' => 6,
            'next_attempt_at' => null,
        ]);

        $this->artisan('hospital:sync-records')
            ->expectsOutputToContain('1 conflict(s) need manual review; 1 remain in the queue.')
            ->expectsOutputToContain("Queued invoices record {$recordId}: conflict; attempts: 6.")
            ->assertSuccessful();
    }

    public function test_new_http_conflict_is_parked_for_manual_review_without_backoff_retries(): void
    {
        $hospital = $this->createHospital('record-sync-new-conflict');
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
            'record_type' => 'invoices',
            'record_id' => $recordId,
            'operation' => 'upsert',
            'payload' => json_encode(['id' => $recordId], JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://central.example.test/api/sync/records' => Http::response([
            'message' => 'The central record changed since the local copy last synchronized.',
        ], 409)]);

        $this->artisan('hospital:sync-records', ['--limit' => 1])
            ->expectsOutputToContain('1 conflict(s) need manual review; 1 remain in the queue.')
            ->expectsOutputToContain("Queued invoices record {$recordId}: conflict; attempts: 1.")
            ->assertFailed();

        $this->assertDatabaseHas('hospital_sync_outbox', [
            'hospital_id' => $hospital->id,
            'record_type' => 'invoices',
            'record_id' => $recordId,
            'status' => 'conflict',
            'attempts' => 1,
            'next_attempt_at' => null,
            'last_error' => 'HTTP 409: The central record changed since the local copy last synchronized.',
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

    public function test_sync_status_summary_combines_patient_and_other_record_queues(): void
    {
        $hospital = $this->createHospital('record-sync-summary');
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => (string) $hospital->id,
        ]);

        DB::table('patient_sync_outbox')->insert([
            'id' => (string) Str::uuid(),
            'hospital_id' => $hospital->id,
            'patient_id' => (string) Str::uuid(),
            'payload' => json_encode(['first_name' => 'Test'], JSON_THROW_ON_ERROR),
            'status' => 'failed',
            'attempts' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('hospital_sync_outbox')->insert([
            'id' => (string) Str::uuid(),
            'hospital_id' => $hospital->id,
            'record_type' => 'invoices',
            'record_id' => (string) Str::uuid(),
            'operation' => 'upsert',
            'payload' => json_encode(['status' => 'unpaid'], JSON_THROW_ON_ERROR),
            'status' => 'conflict',
            'attempts' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)
            ->get(route('sync.outbox'))
            ->assertOk()
            ->assertViewHas('counts', [
                'pending' => 0,
                'failed' => 1,
                'processing' => 0,
                'conflict' => 1,
                'sent' => 0,
            ]);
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
