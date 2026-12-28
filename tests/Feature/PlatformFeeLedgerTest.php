<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformFeeLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_platform_admin_can_record_partial_remittance_and_hospital_sees_remaining_balance(): void
    {
        $hospital = $this->hospital('Ledger Hospital', 'ledger-hospital');
        $platformAdmin = User::factory()->create([
            'role' => Role::Admin,
            'hospital_id' => null,
            'is_global_admin' => true,
            'is_platform_super_admin' => true,
            'is_active' => true,
        ]);
        $hospitalAdmin = User::factory()->create([
            'role' => Role::Admin,
            'hospital_id' => $hospital->id,
            'is_active' => true,
        ]);
        $this->recordPatientPaidPlatformFees($hospital, 200000);

        $this->actingAs($platformAdmin)
            ->get(route('global-admin.platform-fees.index'))
            ->assertOk()
            ->assertSee($hospital->name)
            ->assertSee('200,000.00');

        $this->actingAs($platformAdmin)
            ->post(route('global-admin.platform-fees.remittances.store', $hospital), [
                'amount' => 150000,
                'remitted_at' => '2026-12-28',
                'reference' => 'BANK-TRANSFER-150',
                'note' => 'First installment',
            ])
            ->assertRedirect(route('global-admin.platform-fees.show', $hospital));

        $this->assertDatabaseHas('platform_remittances', [
            'hospital_id' => $hospital->id,
            'recorded_by' => $platformAdmin->id,
            'amount' => 150000,
            'reference' => 'BANK-TRANSFER-150',
        ]);

        $this->actingAs($hospitalAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Platform fees');

        $this->actingAs($hospitalAdmin)
            ->get(route('platform-fees.index'))
            ->assertOk()
            ->assertSee('₦200,000.00')
            ->assertSee('₦150,000.00')
            ->assertSee('₦50,000.00')
            ->assertSee('BANK-TRANSFER-150');
    }

    public function test_platform_admin_cannot_record_more_than_the_workspace_balance(): void
    {
        $hospital = $this->hospital('Overpayment Hospital', 'overpayment-hospital');
        $platformAdmin = User::factory()->create([
            'role' => Role::Admin,
            'hospital_id' => null,
            'is_global_admin' => true,
            'is_platform_super_admin' => true,
            'is_active' => true,
        ]);
        $this->recordPatientPaidPlatformFees($hospital, 2000);

        $this->actingAs($platformAdmin)
            ->from(route('global-admin.platform-fees.show', $hospital))
            ->post(route('global-admin.platform-fees.remittances.store', $hospital), [
                'amount' => 2000.01,
                'remitted_at' => '2026-12-28',
            ])
            ->assertSessionHasErrors('amount');

        $this->assertDatabaseCount('platform_remittances', 0);
    }

    public function test_hospital_admin_sees_only_their_own_platform_fee_ledger(): void
    {
        $hospital = $this->hospital('Visible Hospital', 'visible-hospital');
        $otherHospital = $this->hospital('Hidden Hospital', 'hidden-hospital');
        $hospitalAdmin = User::factory()->create([
            'role' => Role::Admin,
            'hospital_id' => $hospital->id,
            'is_active' => true,
        ]);
        $this->recordPatientPaidPlatformFees($hospital, 2000);
        $this->recordPatientPaidPlatformFees($otherHospital, 9000);

        $this->actingAs($hospitalAdmin)
            ->get(route('platform-fees.index'))
            ->assertOk()
            ->assertSee('₦2,000.00')
            ->assertDontSee('₦9,000.00')
            ->assertDontSee($otherHospital->name);
    }

    public function test_platform_fee_paid_by_online_split_is_not_counted_as_a_hospital_remittance_due(): void
    {
        $hospital = $this->hospital('Online Split Hospital', 'online-split-hospital');
        $hospitalAdmin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $this->recordPatientPaidPlatformFees($hospital, 2000, 'online');

        $this->actingAs($hospitalAdmin)
            ->get(route('platform-fees.index'))
            ->assertOk()
            ->assertSee('₦2,000.00')
            ->assertSee('Received through Paystack')
            ->assertSee('Outstanding balance')
            ->assertSee('₦0.00');
    }

    private function hospital(string $name, string $slug): Hospital
    {
        return Hospital::create([
            'name' => $name,
            'slug' => $slug,
            'is_active' => true,
        ]);
    }

    private function recordPatientPaidPlatformFees(Hospital $hospital, float $amount, string $method = 'cash'): void
    {
        $context = app(HospitalContext::class);
        $context->set($hospital->id);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => strtoupper(substr($hospital->slug, 0, 3)).'-26-00001',
            'first_name' => 'Ada',
            'last_name' => 'Patient',
            'gender' => 'female',
            'date_of_birth' => '1990-01-01',
        ]);
        $invoice = Invoice::create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
        ]);
        $item = InvoiceItem::create([
            'hospital_id' => $hospital->id,
            'invoice_id' => $invoice->id,
            'category' => 'platform_registration',
            'description' => 'Patient registration platform fee',
            'quantity' => 1,
            'unit_price' => $amount,
        ]);
        $payment = Payment::create([
            'hospital_id' => $hospital->id,
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'method' => $method,
        ]);
        $item->update(['payment_id' => $payment->id]);
        $context->set(null);
    }
}
