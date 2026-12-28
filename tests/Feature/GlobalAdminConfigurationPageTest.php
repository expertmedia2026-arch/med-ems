<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\HospitalWorkflow;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionProperty;
use Tests\TestCase;

class GlobalAdminConfigurationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_configuration_pages_show_the_current_saved_workspace_configuration(): void
    {
        $globalAdmin = User::factory()->create([
            'role' => Role::Admin,
            'hospital_id' => null,
            'is_global_admin' => true,
            'is_platform_super_admin' => true,
            'is_active' => true,
        ]);
        $hospital = Hospital::create([
            'name' => 'Chinonso Specialist Hospital',
            'slug' => 'chinonso-specialist-hospital',
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        foreach ([
            'laboratory' => true,
            'external_lab' => true,
            'pharmacy' => false,
        ] as $module => $enabled) {
            HospitalModule::create([
                'hospital_id' => $hospital->id,
                'module' => $module,
                'enabled' => $enabled,
            ]);
        }
        HospitalWorkflow::create([
            'hospital_id' => $hospital->id,
            'workflow' => 'admission',
            'version' => 1,
            'definition' => ['template' => 'current', 'sections' => [], 'custom_fields' => []],
            'is_active' => true,
            'published_at' => now(),
        ]);
        Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'CSH-26-00001',
            'first_name' => 'Adaeze',
            'last_name' => 'Okafor',
            'gender' => 'female',
            'date_of_birth' => '1990-06-12',
        ]);

        $this->setApplicationRunningInConsole(false);

        try {
            $this->actingAs($globalAdmin)
                ->get(route('global-admin.hospitals.index'))
                ->assertOk()
                ->assertSee('Chinonso Specialist Hospital')
                ->assertSee('Laboratory')
                ->assertSee('External lab referrals')
                ->assertViewHas('hospitals', function ($hospitals) use ($hospital): bool {
                    $configuredHospital = $hospitals->firstWhere('id', $hospital->id);

                    return $configuredHospital?->enabled_modules === ['laboratory', 'external_lab']
                        && (int) $configuredHospital->patient_count === 1;
                });

            $this->actingAs($globalAdmin)
                ->get(route('global-admin.configuration'))
                ->assertOk()
                ->assertSee('Current workspace configurations')
                ->assertSee('Chinonso Specialist Hospital')
                ->assertSee('2 enabled')
                ->assertSee('Current')
                ->assertSee('Configure workspace');

            $editResponse = $this->actingAs($globalAdmin)
                ->get(route('global-admin.hospitals.edit', $hospital))
                ->assertOk()
                ->assertSee('Current saved configuration')
                ->assertSee('2 modules enabled');

            $this->assertMatchesRegularExpression('/name="modules\[\]" value="laboratory"[^>]*checked/', $editResponse->getContent());
            $this->assertDoesNotMatchRegularExpression('/name="modules\[\]" value="pharmacy"[^>]*checked/', $editResponse->getContent());
        } finally {
            $this->setApplicationRunningInConsole(true);
        }
    }

    private function setApplicationRunningInConsole(bool $runningInConsole): void
    {
        $property = new ReflectionProperty(app(), 'isRunningInConsole');
        $property->setValue(app(), $runningInConsole);
    }
}
