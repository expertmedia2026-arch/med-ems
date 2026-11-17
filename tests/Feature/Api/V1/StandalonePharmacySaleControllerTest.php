<?php

namespace Tests\Feature\Api\V1;

use App\Enums\Role;
use App\Models\Department;
use App\Models\Drug;
use App\Models\DrugStockBatch;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StandalonePharmacySaleControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_standalone_pharmacy_api_exposes_products_and_complete_retail_sales_workflow(): void
    {
        [$pharmacy, $admin] = $this->standalonePharmacy();
        $drug = Drug::create([
            'hospital_id' => $pharmacy->id,
            'name' => 'Amoxicillin',
            'form' => 'Capsule',
            'strength' => '500mg',
            'unit_price' => 350,
            'stock_quantity' => 30,
            'reserved_quantity' => 0,
            'reorder_level' => 5,
            'is_active' => true,
        ]);
        DrugStockBatch::create([
            'hospital_id' => $pharmacy->id,
            'drug_id' => $drug->id,
            'batch_number' => 'AMX-API-01',
            'quantity_received' => 30,
            'quantity_remaining' => 30,
            'expiry_date' => today()->addMonths(8),
            'received_by' => $admin->id,
            'received_at' => now(),
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/standalone-pharmacy/products')
            ->assertOk()
            ->assertJsonPath('data.0.display_name', 'Amoxicillin 500mg (Capsule)')
            ->assertJsonPath('data.0.stock_batches.0.batch_number', 'AMX-API-01');

        $created = $this->postJson('/api/v1/standalone-pharmacy/sales', [
            'customer_name' => 'Adaeze Okafor',
            'payment_method' => 'pos',
            'items' => [['drug_id' => $drug->id, 'quantity' => 4]],
        ])->assertCreated()
            ->assertJsonPath('data.total', 1400)
            ->assertJsonPath('data.items.0.quantity', 4);

        $this->getJson('/api/v1/standalone-pharmacy/sales')
            ->assertOk()
            ->assertJsonPath('data.summary.sales', 1)
            ->assertJsonPath('data.summary.revenue', 1400)
            ->assertJsonPath('data.items.0.customer_name', 'Adaeze Okafor');

        $this->getJson('/api/v1/standalone-pharmacy/sales/'.$created->json('data.id'))
            ->assertOk()
            ->assertJsonPath('data.items.0.drug_name', 'Amoxicillin 500mg (Capsule)');
    }

    public function test_hospital_workspace_cannot_access_standalone_pharmacy_api(): void
    {
        $hospital = Hospital::create([
            'name' => 'Regular Hospital',
            'slug' => 'regular-hospital-api',
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        HospitalModule::create(['hospital_id' => $hospital->id, 'module' => 'pharmacy', 'enabled' => true]);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/standalone-pharmacy/sales')->assertForbidden();
    }

    /** @return array{Hospital, User} */
    private function standalonePharmacy(): array
    {
        $pharmacy = Hospital::create([
            'name' => 'Adaobi Pharmacy',
            'slug' => 'adaobi-pharmacy-api',
            'facility_type' => 'standalone_pharmacy',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $pharmacy->id, 'name' => $pharmacy->name]);
        HospitalModule::create(['hospital_id' => $pharmacy->id, 'module' => 'pharmacy', 'enabled' => true]);
        $department = Department::create(['hospital_id' => $pharmacy->id, 'name' => Department::PHARMACY_NAME]);
        $admin = User::factory()->create([
            'hospital_id' => $pharmacy->id,
            'department_id' => $department->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        return [$pharmacy, $admin];
    }
}
