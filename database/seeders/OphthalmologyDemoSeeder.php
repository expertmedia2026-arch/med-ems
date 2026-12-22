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
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\StaffDuty;
use App\Models\User;
use App\Services\GlobalAdminHospitalService;
use App\Support\HospitalContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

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
                $this->seedDiagnosticTests($departments['Ophthalmology']);
                $this->seedPatients();

                $departments['Ophthalmology']->update(['hod_id' => $staff['doctor']->id]);
                $departments[Department::FINANCE_NAME]->update(['hod_id' => $staff['accountant']->id]);
            }, 3);
        } finally {
            $context->set($previousHospitalId);
        }

        $this->command?->info('Ophthalmology demo hospital is ready (ID '.$hospital->id.').');
        $this->call(OphthalmologyWorkflowDemoSeeder::class);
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

        $enabledModules = ['inpatient', 'appointments', 'laboratory', 'staff_roster', 'finance_reports', 'patient_id_card'];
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
     * @return array{admin: User, receptionist: User, receptionist_2: User, doctor: User, surgeon: User, optometrist: User, nurse: User, theatre_nurse: User, lab_technician: User, accountant: User}
     */
    private function seedStaff(array $departments): array
    {
        $formerClinicNurse = User::query()->where('email', 'clinic.nurse@visioncare-demo.test')->first();
        if ($formerClinicNurse && ! User::query()->where('email', 'diagnostics@visioncare-demo.test')->exists()) {
            $formerClinicNurse->update(['email' => 'diagnostics@visioncare-demo.test']);
        }

        $staffDetails = [
            'admin' => ['Hospital Administrator', 'admin@visioncare-demo.test', Role::Admin, null],
            'receptionist' => ['Front Desk Receptionist', 'reception@visioncare-demo.test', Role::Receptionist, 'Ophthalmology'],
            'receptionist_2' => ['Patient Services Coordinator', 'appointments@visioncare-demo.test', Role::Receptionist, 'Ophthalmology'],
            'doctor' => ['Dr. Ada Okafor', 'doctor@visioncare-demo.test', Role::Doctor, 'Ophthalmology'],
            'surgeon' => ['Dr. Tunde Balogun', 'surgeon@visioncare-demo.test', Role::Doctor, 'Ophthalmology'],
            'optometrist' => ['Dr. Nneka Obi', 'optometrist@visioncare-demo.test', Role::Doctor, 'Ophthalmology'],
            'nurse' => ['Nurse Chika Eze', 'nurse@visioncare-demo.test', Role::Nurse, 'Ophthalmology'],
            'theatre_nurse' => ['Nurse Sola Ogun', 'theatre.nurse@visioncare-demo.test', Role::Nurse, 'Ophthalmology'],
            'lab_technician' => ['Ayo Bakare, Ophthalmic Diagnostic Technician', 'diagnostics@visioncare-demo.test', Role::Lab, 'Ophthalmology'],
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

        foreach (['doctor', 'surgeon', 'optometrist'] as $doctorKey) {
            foreach ([2, 9, 16] as $daysAhead) {
                DoctorAvailability::updateOrCreate(
                    ['doctor_id' => $staff[$doctorKey]->id, 'date' => now()->addDays($daysAhead)->toDateString()],
                );
            }
        }

        if (HospitalModule::query()->where('module', 'staff_roster')->where('enabled', true)->exists()) {
            $this->seedStaffRoster($staff);
        }

        return $staff;
    }

    /** @param array<string, User> $staff */
    private function seedStaffRoster(array $staff): void
    {
        $weekStart = now()->startOfWeek();

        foreach (['doctor', 'surgeon', 'optometrist'] as $index => $doctorKey) {
            StaffDuty::updateOrCreate(
                ['user_id' => $staff[$doctorKey]->id, 'duty_date' => $weekStart->copy()->addDays($index * 2)->toDateString()],
                ['shift' => '24_hour', 'assigned_by' => $staff['admin']->id],
            );
        }

        foreach (['nurse', 'theatre_nurse'] as $nurseIndex => $nurseKey) {
            foreach (range(0, 6) as $day) {
                StaffDuty::updateOrCreate(
                    ['user_id' => $staff[$nurseKey]->id, 'duty_date' => $weekStart->copy()->addDays($day)->toDateString()],
                    [
                        'shift' => $nurseIndex === 2 ? 'night' : 'morning',
                        'assigned_by' => $staff['admin']->id,
                    ],
                );
            }
        }

        foreach (range(0, 4) as $day) {
            StaffDuty::updateOrCreate(
                ['user_id' => $staff['lab_technician']->id, 'duty_date' => $weekStart->copy()->addDays($day)->toDateString()],
                ['shift' => 'morning', 'assigned_by' => $staff['admin']->id],
            );
        }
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
            ['Cataract surgery', 'procedure', 'Cataract extraction procedure fee.', 250000],
            ['Minor eye procedure', 'procedure', 'Minor ophthalmic procedure fee.', 50000],
            ['Spectacle fitting', 'supply', 'Frame fitting and dispensing service.', 5000],
        ] as [$name, $category, $description, $price]) {
            DepartmentService::updateOrCreate(
                ['department_id' => $department->id, 'name' => $name],
                ['category' => $category, 'description' => $description, 'price' => $price, 'is_active' => true],
            );
        }

        DepartmentService::query()
            ->where('department_id', $department->id)
            ->whereIn('name', ['Visual acuity test', 'Refraction test', 'Tonometry', 'OCT scan'])
            ->delete();
    }

    private function seedDiagnosticTests(Department $department): void
    {
        foreach ([
            ['OPH-VA', 'Visual acuity test', 'Visual acuity', 'Clinical examination', 2500, 2, 'Distance and near visual acuity assessment for each eye.'],
            ['OPH-REF', 'Refraction test', 'Refraction', 'Clinical examination', 5000, 4, 'Objective and subjective refraction with spectacle prescription findings.'],
            ['OPH-TON', 'Tonometry', 'Intraocular pressure', 'Clinical examination', 4000, 2, 'Intraocular pressure measurement for both eyes.'],
            ['OPH-OCT', 'OCT scan', 'Ophthalmic imaging', 'Imaging', 15000, 24, 'Optical coherence tomography imaging and report.'],
        ] as [$code, $name, $category, $sampleType, $price, $turnaroundHours, $description]) {
            LabTest::updateOrCreate(
                ['department_id' => $department->id, 'name' => $name],
                [
                    'code' => $code,
                    'category' => $category,
                    'sample_type' => $sampleType,
                    'turnaround_hours' => $turnaroundHours,
                    'description' => $description,
                    'price' => $price,
                    'is_active' => true,
                ],
            );
        }
    }

    private function seedPatients(): void
    {
        $patients = [
            ['Amara', 'Okafor', 'female', '1988-05-14'], ['Chinedu', 'Eze', 'male', '1961-07-22'],
            ['Ifeoma', 'Nwosu', 'female', '1954-03-14'], ['Tunde', 'Balogun', 'male', '1948-11-05'],
            ['Ngozi', 'Obi', 'female', '1972-05-30'], ['Kelechi', 'Okeke', 'male', '1980-06-08'],
            ['Nneka', 'Madu', 'female', '1968-01-19'], ['Emeka', 'Nwankwo', 'male', '1986-10-16'],
            ['Adaeze', 'Umeh', 'female', '1977-02-18'], ['Obinna', 'Ezeani', 'male', '1958-09-12'],
            ['Chiamaka', 'Onoh', 'female', '1991-12-03'], ['Ikenna', 'Anyanwu', 'male', '1976-04-25'],
            ['Oluchi', 'Nnaji', 'female', '1984-05-23'], ['Nnamdi', 'Okorie', 'male', '1946-02-27'],
            ['Ugochi', 'Nwafor', 'female', '1996-08-28'], ['Chukwudi', 'Onyema', 'male', '1965-08-09'],
            ['Amarachi', 'Ekwueme', 'female', '1985-03-02'], ['Somtochukwu', 'Udeh', 'male', '1994-07-11'],
            ['Ogechi', 'Onuoha', 'female', '1969-10-07'], ['Ifeanyi', 'Nnamani', 'male', '1970-05-06'],
        ];

        foreach ($patients as $index => [$firstName, $lastName, $gender, $dateOfBirth]) {
            $number = $index + 1;
            Patient::updateOrCreate(
                ['email' => $number === 1 ? 'sample.patient@visioncare-demo.test' : sprintf('patient%02d@visioncare-demo.test', $number)],
                [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'gender' => $gender,
                    'date_of_birth' => $dateOfBirth,
                    'phone' => sprintf('0807000%04d', $number),
                    'address' => 'Lagos, Nigeria',
                    'hospital_number' => sprintf('VC-OPH-%05d', $number),
                ],
            );
        }
    }
}
