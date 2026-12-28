<?php

namespace Tests\Feature;

use App\Enums\VisitStatus;
use App\Models\Hospital;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\BillingService;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PatientPlatformFeesTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_patient_registration_adds_the_registration_and_platform_fees(): void
    {
        $hospital = Hospital::create([
            'name' => 'Platform Fee Hospital',
            'slug' => 'platform-fee-hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create([
            'hospital_id' => $hospital->id,
            'name' => $hospital->name,
            'registration_fee' => 3500,
        ]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'first_name' => 'Ada',
            'last_name' => 'Okafor',
            'gender' => 'female',
            'date_of_birth' => '1990-04-12',
        ]);

        $invoice = app(BillingService::class)->registrationInvoiceFor($patient);

        $this->assertSame(5500.0, (float) $invoice?->fresh()->total);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice?->id,
            'category' => 'registration',
            'unit_price' => 3500,
        ]);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice?->id,
            'category' => 'platform_registration',
            'unit_price' => 2000,
        ]);
        $this->assertSame($invoice?->id, app(BillingService::class)->registrationInvoiceFor($patient)?->id);
    }

    public function test_monthly_platform_fee_is_added_once_to_the_first_visit_each_month(): void
    {
        $hospital = Hospital::create([
            'name' => 'Monthly Fee Hospital',
            'slug' => 'monthly-fee-hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'first_name' => 'Tunde',
            'last_name' => 'Adeyemi',
            'gender' => 'male',
            'date_of_birth' => '1988-08-20',
        ]);
        $billing = app(BillingService::class);
        $firstVisit = $this->visit($patient, now()->startOfMonth()->addDay());
        $secondVisit = $this->visit($patient, now()->startOfMonth()->addDays(5));
        $nextMonthVisit = $this->visit($patient, now()->addMonth()->startOfMonth()->addDay());

        $billing->invoiceFor($firstVisit);
        $billing->invoiceFor($secondVisit);
        $billing->invoiceFor($nextMonthVisit);

        $this->assertSame(1, $firstVisit->invoice->items()->where('category', 'monthly_platform')->count());
        $this->assertSame(0, $secondVisit->invoice->items()->where('category', 'monthly_platform')->count());
        $this->assertSame(1, $nextMonthVisit->invoice->items()->where('category', 'monthly_platform')->count());
    }

    public function test_new_patient_visit_sync_includes_registration_platform_fee(): void
    {
        $hospital = Hospital::create([
            'name' => 'Referral Fee Hospital',
            'slug' => 'referral-fee-hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create([
            'hospital_id' => $hospital->id,
            'name' => $hospital->name,
            'registration_fee' => 3000,
        ]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'first_name' => 'Musa',
            'last_name' => 'Bello',
            'gender' => 'male',
            'date_of_birth' => '1987-03-22',
        ]);
        $visit = $this->visit($patient, now());

        $invoice = app(BillingService::class)->syncFor($visit, includeRegistrationFee: true);

        $this->assertSame(6000.0, (float) $invoice->total);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice->id,
            'category' => 'platform_registration',
            'unit_price' => 2000,
        ]);
        $this->assertDatabaseHas('invoice_items', [
            'invoice_id' => $invoice->id,
            'category' => 'monthly_platform',
            'unit_price' => 1000,
        ]);
    }

    private function visit(Patient $patient, Carbon $checkedInAt): Visit
    {
        return Visit::create([
            'hospital_id' => $patient->hospital_id,
            'patient_id' => $patient->id,
            'type' => 'lab_only',
            'status' => VisitStatus::LabOnly,
            'checked_in_at' => $checkedInAt,
        ]);
    }
}
