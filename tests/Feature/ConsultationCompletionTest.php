<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Enums\WorkStatus;
use App\Models\Department;
use App\Models\Hospital;
use App\Models\HospitalSetting;
use App\Models\LabRequest;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsultationCompletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_can_complete_a_consultation_while_an_investigation_is_pending(): void
    {
        $hospital = Hospital::create([
            'name' => 'Continuity Hospital',
            'slug' => 'continuity-hospital',
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        $clinicalDepartment = Department::create(['hospital_id' => $hospital->id, 'name' => 'General Medicine']);
        $laboratoryDepartment = Department::create(['hospital_id' => $hospital->id, 'name' => 'Laboratory']);
        $doctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $clinicalDepartment->id,
            'role' => Role::Doctor,
            'is_active' => true,
        ]);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'CH-26-00001',
            'first_name' => 'Ifeoma',
            'last_name' => 'Okafor',
            'gender' => 'female',
            'date_of_birth' => '1992-04-10',
        ]);
        $visit = Visit::create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'department_id' => $clinicalDepartment->id,
            'status' => VisitStatus::InConsultation,
            'checked_in_at' => now()->subHour(),
            'consulted_at' => now()->subMinutes(45),
        ]);
        $labTest = LabTest::create([
            'hospital_id' => $hospital->id,
            'department_id' => $laboratoryDepartment->id,
            'name' => 'Full Blood Count',
            'code' => 'FBC',
            'price' => 5000,
            'is_active' => true,
        ]);
        $labRequest = LabRequest::create([
            'hospital_id' => $hospital->id,
            'visit_id' => $visit->id,
            'lab_test_id' => $labTest->id,
            'requested_by' => $doctor->id,
            'status' => WorkStatus::Pending,
        ]);

        $this->actingAs($doctor)
            ->get(route('consultations.show', $visit))
            ->assertOk()
            ->assertSee('will remain in the laboratory queue')
            ->assertDontSee('This consultation must remain open');

        $this->actingAs($doctor)
            ->put(route('consultations.complete', $visit), [
                'diagnosis' => 'Suspected bacterial infection',
                'clinical_notes' => 'Review pending laboratory result when available.',
            ])
            ->assertRedirect(route('consultations.index'));

        $this->assertSame(VisitStatus::Completed, $visit->refresh()->status);
        $this->assertSame(WorkStatus::Pending, $labRequest->refresh()->status);
        $this->assertDatabaseHas('invoice_items', [
            'billable_type' => $labRequest->getMorphClass(),
            'billable_id' => $labRequest->id,
            'category' => 'lab',
        ]);
    }
}
