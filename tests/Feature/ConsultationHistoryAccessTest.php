<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Department;
use App\Models\Hospital;
use App\Models\HospitalSetting;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConsultationHistoryAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_history_list_is_personal_while_other_completed_consultations_remain_viewable(): void
    {
        [$hospital, $reader, $assignedDoctor, $assignedDepartment] = $this->hospitalWithDoctors();
        $otherDoctorsVisit = $this->completedVisit($hospital, $assignedDoctor, $assignedDepartment);
        $readersVisit = $this->completedVisit(
            $hospital,
            $reader,
            $reader->department,
            'HCA-26-00002',
            'Chinedu',
            'Okafor',
        );

        $this->actingAs($reader)
            ->get(route('consultations.history.index'))
            ->assertOk()
            ->assertSee('My consultation history')
            ->assertSee('Chinedu Okafor')
            ->assertSee(route('consultations.history', $readersVisit))
            ->assertDontSee('Adaeze Nwosu')
            ->assertDontSee($assignedDoctor->name);

        $this->actingAs($reader)
            ->get(route('consultations.history', $otherDoctorsVisit))
            ->assertOk()
            ->assertSee('Malaria with dehydration')
            ->assertSee('Oral fluids and antimalarial treatment');

        $this->actingAs($reader)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('My consultation history');
    }

    public function test_doctor_cannot_edit_an_active_consultation_assigned_to_another_doctor(): void
    {
        [$hospital, $reader, $assignedDoctor, $assignedDepartment] = $this->hospitalWithDoctors();
        $patient = $this->patient($hospital, 'HCA-26-00002', 'Chinedu', 'Okafor');
        $visit = Visit::create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'doctor_id' => $assignedDoctor->id,
            'department_id' => $assignedDepartment->id,
            'status' => VisitStatus::InConsultation,
            'complaint' => 'Original complaint',
            'checked_in_at' => now()->subHour(),
            'consulted_at' => now()->subMinutes(45),
        ]);

        $this->actingAs($reader)
            ->put(route('consultations.update', $visit), ['diagnosis' => 'Unauthorized change'])
            ->assertForbidden();

        $this->assertNull($visit->refresh()->diagnosis);
    }

    public function test_doctor_cannot_view_a_consultation_from_another_hospital(): void
    {
        [, $reader] = $this->hospitalWithDoctors();
        [$otherHospital, , $otherAssignedDoctor, $otherDepartment] = $this->hospitalWithDoctors('Second Hospital');
        $otherVisit = $this->completedVisit($otherHospital, $otherAssignedDoctor, $otherDepartment, 'SH-26-00001');

        $this->actingAs($reader)
            ->get(route('consultations.history', $otherVisit->id))
            ->assertNotFound();
    }

    /** @return array{Hospital, User, User, Department} */
    private function hospitalWithDoctors(string $name = 'Health Centre Alpha'): array
    {
        $hospital = Hospital::create([
            'name' => $name,
            'slug' => str($name)->slug().'-'.fake()->unique()->numberBetween(100, 999),
            'facility_type' => 'hospital',
            'is_active' => true,
        ]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name]);
        $readerDepartment = Department::create([
            'hospital_id' => $hospital->id,
            'name' => 'Family Medicine',
        ]);
        $assignedDepartment = Department::create([
            'hospital_id' => $hospital->id,
            'name' => 'Internal Medicine',
        ]);
        $reader = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $readerDepartment->id,
            'role' => Role::Doctor,
            'is_active' => true,
        ]);
        $assignedDoctor = User::factory()->create([
            'hospital_id' => $hospital->id,
            'department_id' => $assignedDepartment->id,
            'name' => 'Dr. Chukwudi Eze',
            'role' => Role::Doctor,
            'is_active' => true,
        ]);

        return [$hospital, $reader, $assignedDoctor, $assignedDepartment];
    }

    private function completedVisit(
        Hospital $hospital,
        User $doctor,
        Department $department,
        string $hospitalNumber = 'HCA-26-00001',
        string $firstName = 'Adaeze',
        string $lastName = 'Nwosu',
    ): Visit {
        $patient = $this->patient($hospital, $hospitalNumber, $firstName, $lastName);

        return Visit::create([
            'hospital_id' => $hospital->id,
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'department_id' => $department->id,
            'status' => VisitStatus::Completed,
            'complaint' => 'Fever and weakness',
            'diagnosis' => 'Malaria with dehydration',
            'clinical_notes' => 'Oral fluids and antimalarial treatment',
            'checked_in_at' => now()->subDays(2),
            'consulted_at' => now()->subDays(2)->addHour(),
            'closed_at' => now()->subDays(2)->addHours(2),
        ]);
    }

    private function patient(
        Hospital $hospital,
        string $hospitalNumber,
        string $firstName,
        string $lastName,
    ): Patient {
        return Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => $hospitalNumber,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'gender' => 'female',
            'date_of_birth' => '1990-05-12',
        ]);
    }
}
