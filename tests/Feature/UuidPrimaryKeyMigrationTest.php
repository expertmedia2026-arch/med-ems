<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Hospital;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\User;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class UuidPrimaryKeyMigrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (env('UUID_MIGRATION_TEST') !== '1' || DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Run this test against the isolated PostgreSQL database after the UUID migration.');
        }
    }

    public function test_postgresql_models_create_and_query_uuid_primary_keys_with_uuid_tenant_foreign_keys(): void
    {
        $hospital = Hospital::query()->firstOrFail();
        app(HospitalContext::class)->set($hospital->getKey());

        $patient = Patient::query()->create([
            'hospital_number' => 'UUID-PHASE1-'.Str::upper(Str::random(8)),
            'first_name' => 'Test',
            'last_name' => 'Patient',
            'gender' => 'unknown',
            'date_of_birth' => '2000-01-01',
        ]);

        $this->assertTrue(Str::isUuid($patient->getKey()));
        $this->assertSame((string) $hospital->getKey(), (string) $patient->hospital_id);
        $this->assertSame($patient->getKey(), Patient::query()->findOrFail($patient->getKey())->getKey());

        $otherHospital = Hospital::query()->create([
            'name' => 'UUID Isolation Test Hospital',
            'slug' => 'uuid-isolation-'.Str::lower(Str::random(8)),
        ]);
        app(HospitalContext::class)->set($otherHospital->getKey());
        $this->assertNull(Patient::query()->find($patient->getKey()));
    }

    public function test_uuid_pivots_and_polymorphic_sanctum_and_notification_links_still_resolve(): void
    {
        $token = PersonalAccessToken::query()->firstOrFail();
        $this->assertInstanceOf(User::class, $token->tokenable);
        $this->assertInstanceOf(Role::class, $token->tokenable->role);

        $notification = DatabaseNotification::query()->firstOrFail();
        $this->assertNotNull($notification->notifiable);

        $appointmentRow = DB::table('appointments')
            ->join('appointment_lab_test', 'appointment_lab_test.appointment_id', '=', 'appointments.id')
            ->select('appointments.id', 'appointments.hospital_id')
            ->first();
        $this->assertNotNull($appointmentRow);
        app(HospitalContext::class)->set($appointmentRow->hospital_id);
        $appointment = Appointment::query()->findOrFail($appointmentRow->id);
        $this->assertTrue($appointment->labTests()->exists());

        $invoiceItemRow = DB::table('invoice_items')->whereNotNull('billable_id')->first();
        $this->assertNotNull($invoiceItemRow);
        app(HospitalContext::class)->set($invoiceItemRow->hospital_id);
        $invoiceItem = InvoiceItem::query()->findOrFail($invoiceItemRow->id);
        $this->assertNotNull($invoiceItem->billable);
    }
}
