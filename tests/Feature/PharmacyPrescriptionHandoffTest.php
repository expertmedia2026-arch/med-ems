<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Department;
use App\Models\Drug;
use App\Models\Hospital;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Models\Visit;
use App\Notifications\HospitalActionNotification;
use App\Services\PharmacyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PharmacyPrescriptionHandoffTest extends TestCase
{
    use RefreshDatabase;

    public function test_prescriptions_wait_for_explicit_order_and_dispensing_waits_for_payment(): void
    {
        Notification::fake();
        $hospital = Hospital::query()->create([
            'name' => 'Pharmacy Workflow Hospital',
            'slug' => 'pharmacy-workflow-hospital',
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::query()->create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        $department = Department::query()->create(['hospital_id' => $hospital->id, 'name' => 'General Medicine']);
        $pharmacyDepartment = Department::query()->create(['hospital_id' => $hospital->id, 'name' => Department::PHARMACY_NAME]);
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Doctor,
            'is_active' => true,
        ]);
        $nurse = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $department->id,
            'role' => Role::Nurse,
            'is_active' => true,
        ]);
        $pharmacist = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $pharmacyDepartment->id,
            'role' => Role::Pharmacist,
            'is_active' => true,
        ]);
        $patient = Patient::query()->create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'PHARM-001',
            'first_name' => 'Ada',
            'last_name' => 'Testpatient',
            'gender' => 'female',
            'date_of_birth' => '1990-03-04',
        ]);
        $visit = Visit::query()->create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'department_id' => $department->id,
            'status' => VisitStatus::InConsultation,
            'checked_in_at' => now(),
        ]);
        $drug = Drug::query()->create([
            'hospital_id' => $hospital->id,
            'name' => 'Test medicine',
            'form' => 'tablet',
            'strength' => '250 mg',
            'unit_price' => 100,
            'stock_quantity' => 10,
            'reserved_quantity' => 0,
            'reorder_level' => 1,
            'is_active' => true,
        ]);

        config(['offline.is_local_server' => true, 'offline.hospital_id' => (string) $hospital->id]);

        $this->actingAs($doctor)
            ->post(route('consultations.prescriptions.store', $visit), [
                'drug_id' => $drug->id,
                'dosage' => '1 tablet',
                'frequency' => 'Once daily',
                'duration' => '3 days',
                'quantity' => 3,
                'requires_in_facility_administration' => true,
                'required_administration_count' => 1,
            ])
            ->assertRedirect();

        $prescription = $visit->prescriptions()->firstOrFail();
        $this->assertNull($prescription->pharmacy_ordered_at);
        $this->assertSame([], app(PharmacyService::class)->dashboardData()['queue']->all());
        Notification::assertNotSentTo($nurse, HospitalActionNotification::class);
        Notification::assertNotSentTo($pharmacist, HospitalActionNotification::class);

        $visit->update(['status' => VisitStatus::Completed]);
        $this->assertSame([], app(PharmacyService::class)->dashboardData()['queue']->all());
        $visit->update(['status' => VisitStatus::InConsultation]);

        $this->post(route('consultations.prescriptions.place-order', $visit))->assertRedirect();

        $prescription->refresh();
        $this->assertNotNull($prescription->pharmacy_ordered_at);
        Notification::assertSentTo($pharmacist, HospitalActionNotification::class, fn (HospitalActionNotification $notification): bool => true);
        Notification::assertSentTo($nurse, HospitalActionNotification::class, fn (HospitalActionNotification $notification): bool => true);
        $queuedPayload = DB::table('hospital_sync_outbox')
            ->where('record_type', 'prescriptions')
            ->where('record_id', $prescription->id)
            ->latest('queue_order')
            ->value('payload');
        $this->assertNotNull(json_decode((string) $queuedPayload, true)['pharmacy_ordered_at'] ?? null);

        $pharmacy = app(PharmacyService::class);
        $unpaidResult = $pharmacy->dispense($visit, [$prescription->id], $pharmacist->id);
        $this->assertSame(0, $unpaidResult['dispensed']);
        $this->assertContains('Test medicine (not paid)', $unpaidResult['skipped']);

        $payment = Payment::query()->create([
            'invoice_id' => $prescription->invoiceItem->invoice_id,
            'amount' => 300,
            'method' => 'cash',
            'received_by' => $pharmacist->id,
        ]);
        $prescription->invoiceItem->update(['payment_id' => $payment->id]);

        $paidResult = $pharmacy->dispense($visit, [$prescription->id], $pharmacist->id);
        $this->assertSame(1, $paidResult['dispensed']);
        $this->assertSame('completed', $prescription->refresh()->status->value);

        $summary = $pharmacy->dashboardData()['pharmacySummary'];
        $this->assertSame(['items' => 1, 'patients' => 1, 'injections' => 0, 'pharmacists' => 1], $summary);
    }
}
