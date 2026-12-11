<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Department;
use App\Models\DepartmentService;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OphthalmologyDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_a_repeat_safe_ophthalmology_hospital_with_staff_and_accounting(): void
    {
        $otherHospital = Hospital::create([
            'name' => 'Existing Hospital',
            'slug' => 'existing-hospital',
            'is_active' => true,
        ]);
        $otherStaff = User::factory()->create(['hospital_id' => $otherHospital->id]);

        $this->artisan('hospital:seed-ophthalmology-demo')
            ->expectsOutputToContain('Ophthalmology demo hospital is ready')
            ->assertSuccessful();

        $hospital = Hospital::where('slug', 'vision-care-ophthalmology-demo')->firstOrFail();
        $clinic = Department::withoutGlobalScopes()->where('hospital_id', $hospital->id)->where('name', 'Ophthalmology')->firstOrFail();
        $finance = Department::withoutGlobalScopes()->where('hospital_id', $hospital->id)->where('name', Department::FINANCE_NAME)->firstOrFail();

        $this->assertTrue($clinic->has_ward);
        $this->assertSame('external', HospitalSetting::withoutGlobalScopes()->where('hospital_id', $hospital->id)->value('prescription_fulfillment_mode'));
        $this->assertFalse(HospitalModule::withoutGlobalScopes()->where('hospital_id', $hospital->id)->where('module', 'pharmacy')->value('enabled'));
        $this->assertSame(5, User::withoutGlobalScopes()->where('hospital_id', $hospital->id)->count());
        $this->assertSame(Role::Doctor, User::withoutGlobalScopes()->where('email', 'doctor@visioncare-demo.test')->firstOrFail()->role);
        $this->assertSame(Role::ChiefAccountant, User::withoutGlobalScopes()->where('email', 'accountant@visioncare-demo.test')->firstOrFail()->role);
        $this->assertSame($clinic->id, User::withoutGlobalScopes()->where('email', 'doctor@visioncare-demo.test')->value('department_id'));
        $this->assertSame($finance->id, User::withoutGlobalScopes()->where('email', 'accountant@visioncare-demo.test')->value('department_id'));
        $this->assertSame(7, DepartmentService::withoutGlobalScopes()->where('department_id', $clinic->id)->count());
        $this->assertSame(1, Patient::withoutGlobalScopes()->where('hospital_id', $hospital->id)->count());
        $this->assertSame($otherHospital->id, $otherStaff->fresh()->hospital_id);

        $this->artisan('hospital:seed-ophthalmology-demo')->assertSuccessful();

        $this->assertSame(5, User::withoutGlobalScopes()->where('hospital_id', $hospital->id)->count());
        $this->assertSame(7, DepartmentService::withoutGlobalScopes()->where('department_id', $clinic->id)->count());
    }
}
