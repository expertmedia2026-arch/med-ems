<?php

namespace Tests\Feature\Api\V1;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GeneralReportControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_hospital_admin_can_retrieve_the_general_report_api(): void
    {
        [$hospital, $admin] = $this->hospitalAdmin(financeReportsEnabled: true);
        Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'RPT-26-00001',
            'first_name' => 'Chinonso',
            'last_name' => 'Eze',
            'gender' => 'male',
            'date_of_birth' => '1985-03-20',
            'is_nhis' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/reports/general?period=year&year='.now()->year)
            ->assertOk()
            ->assertJsonPath('data.filters.period', 'year')
            ->assertJsonPath('data.patientSummary.registered', 1)
            ->assertJsonPath('data.patientSummary.nhis', 1)
            ->assertJsonPath('data.patientSummary.total', 1);
    }

    public function test_general_report_api_requires_the_finance_reports_module(): void
    {
        [, $admin] = $this->hospitalAdmin(financeReportsEnabled: false);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/reports/general')->assertNotFound();
    }

    /** @return array{Hospital, User} */
    private function hospitalAdmin(bool $financeReportsEnabled): array
    {
        $hospital = Hospital::create([
            'name' => fake()->unique()->company().' Hospital',
            'slug' => fake()->unique()->slug(),
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        HospitalModule::create([
            'hospital_id' => $hospital->id,
            'module' => 'finance_reports',
            'enabled' => $financeReportsEnabled,
        ]);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        return [$hospital, $admin];
    }
}
