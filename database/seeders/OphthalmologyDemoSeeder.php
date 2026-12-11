<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\ConsultationType;
use App\Models\Department;
use App\Models\DepartmentService;
use App\Models\DoctorAvailability;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\HospitalWorkflow;
use App\Models\Patient;
use App\Models\User;
use App\Services\GlobalAdminHospitalService;
use App\Support\HospitalContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OphthalmologyDemoSeeder extends Seeder
{
    private const HOSPITAL_NAME = 'Vision Care Ophthalmology Demo';

    private const HOSPITAL_SLUG = 'vision-care-ophthalmology-demo';

    private const PASSWORD = 'password';

    public function run(): void
    {
        $hospital = Hospital::query()->firstOrCreate(
            ['slug' => self::HOSPITAL_SLUG],
            ['name' => self::HOSPITAL_NAME, 'facility_type' => 'hospital', 'is_active' => true],
        );

        if ($hospital->name !== self::HOSPITAL_NAME) {
            throw new RuntimeException('The demo hospital slug is already used by a different hospital.');
        }

        $context = app(HospitalContext::class);
        $previousHospitalId = $context->id();
        $context->set((int) $hospital->id);

        try {
            DB::transaction(function () use ($hospital): void {
                $this->seedSettings($hospital);
                $departments = $this->seedDepartments();
                $staff = $this->seedStaff($departments);
                $this->seedConsultationTypes($departments['Ophthalmology']);
                $this->seedDepartmentCharges($departments['Ophthalmology']);
                $this->seedPatient();

                $departments['Ophthalmology']->update(['hod_id' => $staff['doctor']->id]);
                $departments[Department::FINANCE_NAME]->update(['hod_id' => $staff['accountant']->id]);
            }, 3);
        } finally {
            $context->set($previousHospitalId);
        }

        $this->command?->info('Ophthalmology demo hospital is ready (ID '.$hospital->id.').');
    }

    private function seedSettings(Hospital $hospital): void
    {
        HospitalSetting::updateOrCreate(
            ['hospital_id' => $hospital->id],
            [
                'name' => $hospital->name,
                'address' => 'Lagos, Nigeria',
                'registration_fee' => 2000,
                'prescription_fulfillment_mode' => 'external',
            ],
        );

        $enabledModules = ['inpatient', 'appointments', 'staff_roster', 'finance_reports', 'patient_id_card'];
        foreach (array_keys(GlobalAdminHospitalService::MODULES) as $module) {
            HospitalModule::updateOrCreate(
                ['hospital_id' => $hospital->id, 'module' => $module],
                ['enabled' => in_array($module, $enabledModules, true)],
            );
        }

        HospitalWorkflow::updateOrCreate(
            ['hospital_id' => $hospital->id, 'workflow' => 'admission', 'version' => 1],
            [
                'definition' => [
                    'template' => 'basic',
                    'sections' => [
                        ['key' => 'admission_details', 'enabled' => true, 'required' => true],
                        ['key' => 'vitals', 'enabled' => true, 'required' => true],
                        ['key' => 'care_notes', 'enabled' => true, 'required' => true],
                    ],
                    'custom_fields' => [],
                ],
                'is_active' => true,
                'published_at' => now(),
            ],
        );
    }

    /** @return array<string, Department> */
    private function seedDepartments(): array
    {
        return [
            'Ophthalmology' => Department::updateOrCreate(
                ['name' => 'Ophthalmology'],
                ['description' => 'Eye consultations, diagnostics, surgery, and follow-up care.', 'has_ward' => true],
            ),
            Department::FINANCE_NAME => Department::updateOrCreate(
                ['name' => Department::FINANCE_NAME],
                ['description' => 'Billing, payments, accounting, and financial reporting.', 'has_ward' => false],
            ),
        ];
    }

    /** @param array<string, Department> $departments
     * @return array{admin: User, receptionist: User, doctor: User, nurse: User, accountant: User}
     */
    private function seedStaff(array $departments): array
    {
        $staffDetails = [
            'admin' => ['Hospital Administrator', 'admin@visioncare-demo.test', Role::Admin, null],
            'receptionist' => ['Front Desk Receptionist', 'reception@visioncare-demo.test', Role::Receptionist, 'Ophthalmology'],
            'doctor' => ['Dr. Ada Okafor', 'doctor@visioncare-demo.test', Role::Doctor, 'Ophthalmology'],
            'nurse' => ['Nurse Chika Eze', 'nurse@visioncare-demo.test', Role::Nurse, 'Ophthalmology'],
            'accountant' => ['Chief Accountant', 'accountant@visioncare-demo.test', Role::ChiefAccountant, Department::FINANCE_NAME],
        ];
        $staff = [];

        foreach ($staffDetails as $key => [$name, $email, $role, $departmentName]) {
            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'role' => $role,
                    'department_id' => $departmentName ? $departments[$departmentName]->id : null,
                    'password' => self::PASSWORD,
                    'email_verified_at' => now(),
                    'is_active' => true,
                ],
            );
            $staff[$key] = $user;
        }

        foreach ([2, 9, 16] as $daysAhead) {
            $availabilityDate = now()->addDays($daysAhead)->toDateString();
            $availabilityExists = DoctorAvailability::query()
                ->where('doctor_id', $staff['doctor']->id)
                ->whereDate('date', $availabilityDate)
                ->exists();

            if (! $availabilityExists) {
                DoctorAvailability::create(['doctor_id' => $staff['doctor']->id, 'date' => $availabilityDate]);
            }
        }

        return $staff;
    }

    private function seedConsultationTypes(Department $department): void
    {
        foreach ([
            ['Comprehensive Eye Consultation', 'Initial ophthalmology assessment.', 10000],
            ['Eye Follow-up Consultation', 'Review of an existing eye condition.', 6000],
            ['Post-operative Eye Review', 'Review after eye surgery.', 5000],
        ] as [$name, $description, $price]) {
            ConsultationType::updateOrCreate(
                ['department_id' => $department->id, 'name' => $name],
                ['description' => $description, 'price' => $price, 'is_active' => true],
            );
        }
    }

    private function seedDepartmentCharges(Department $department): void
    {
        foreach ([
            ['Visual acuity test', 'diagnostic', 'Visual acuity assessment.', 2500],
            ['Refraction test', 'diagnostic', 'Objective and subjective refraction.', 5000],
            ['Tonometry', 'diagnostic', 'Intraocular pressure measurement.', 4000],
            ['OCT scan', 'diagnostic', 'Optical coherence tomography imaging.', 15000],
            ['Cataract surgery', 'procedure', 'Cataract extraction procedure fee.', 250000],
            ['Minor eye procedure', 'procedure', 'Minor ophthalmic procedure fee.', 50000],
            ['Spectacle fitting', 'supply', 'Frame fitting and dispensing service.', 5000],
        ] as [$name, $category, $description, $price]) {
            DepartmentService::updateOrCreate(
                ['department_id' => $department->id, 'name' => $name],
                ['category' => $category, 'description' => $description, 'price' => $price, 'is_active' => true],
            );
        }
    }

    private function seedPatient(): void
    {
        Patient::updateOrCreate(
            ['email' => 'sample.patient@visioncare-demo.test'],
            [
                'first_name' => 'Sample',
                'last_name' => 'Patient',
                'gender' => 'female',
                'date_of_birth' => '1988-05-14',
                'phone' => '08000000001',
                'address' => 'Lagos, Nigeria',
                'hospital_number' => 'VC-OPH-00001',
            ],
        );
    }
}
