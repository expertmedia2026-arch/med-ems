<?php

namespace Database\Seeders;

use App\Enums\AdmissionStatus;
use App\Enums\AppointmentStatus;
use App\Enums\VisitStatus;
use App\Enums\WorkStatus;
use App\Models\Admission;
use App\Models\Appointment;
use App\Models\ConsultationServiceOrder;
use App\Models\ConsultationType;
use App\Models\Department;
use App\Models\DepartmentService;
use App\Models\ExternalLabRequest;
use App\Models\EyeClinicRecord;
use App\Models\Hospital;
use App\Models\Invoice;
use App\Models\LabRequest;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\SurgeryBooking;
use App\Models\User;
use App\Models\Visit;
use App\Services\BillingService;
use App\Support\HospitalContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Seeds consultation, surgery, appointment, admission, and billing examples for Vision Care.
 */
class OphthalmologyWorkflowDemoSeeder extends Seeder
{
    private const HOSPITAL_SLUG = 'vision-care-ophthalmology-demo';

    private const MARKER = '[VISIONCARE_OPHTHALMOLOGY_DEMO]';

    private const PATIENT_EMAILS = [
        'sample.patient@visioncare-demo.test',
        'patient02@visioncare-demo.test',
        'patient03@visioncare-demo.test',
        'patient04@visioncare-demo.test',
        'patient05@visioncare-demo.test',
        'patient06@visioncare-demo.test',
        'patient07@visioncare-demo.test',
        'patient08@visioncare-demo.test',
        'patient09@visioncare-demo.test',
        'patient10@visioncare-demo.test',
        'patient11@visioncare-demo.test',
        'patient12@visioncare-demo.test',
        'patient13@visioncare-demo.test',
        'patient14@visioncare-demo.test',
        'patient15@visioncare-demo.test',
        'patient16@visioncare-demo.test',
        'patient17@visioncare-demo.test',
        'patient18@visioncare-demo.test',
        'patient19@visioncare-demo.test',
        'patient20@visioncare-demo.test',
    ];

    private const STAFF_EMAILS = [
        'admin' => 'admin@visioncare-demo.test',
        'receptionist' => 'reception@visioncare-demo.test',
        'appointmentsClerk' => 'appointments@visioncare-demo.test',
        'doctor' => 'doctor@visioncare-demo.test',
        'surgeon' => 'surgeon@visioncare-demo.test',
        'optometrist' => 'optometrist@visioncare-demo.test',
        'nurse' => 'nurse@visioncare-demo.test',
        'theatreNurse' => 'theatre.nurse@visioncare-demo.test',
        'labTechnician' => 'diagnostics@visioncare-demo.test',
        'cashier' => 'accountant@visioncare-demo.test',
    ];

    /**
     * @param  BillingService  $billing  Creates consultation and registration invoices.
     */
    public function run(BillingService $billing): void
    {
        $hospital = Hospital::query()->where('slug', self::HOSPITAL_SLUG)->first();
        if (! $hospital) {
            throw new RuntimeException('Run the Vision Care ophthalmology foundation seeder first.');
        }

        $context = app(HospitalContext::class);
        $previousHospitalId = $context->id();
        $context->set((int) $hospital->id);

        try {
            if (Visit::query()->where('clinical_notes', 'like', '%'.self::MARKER.'%')->exists()) {
                $this->migrateDiagnosticsToLaboratory($hospital);
                $this->command?->info('Vision Care workflow demo exists; its diagnostic services are now managed by Laboratory.');

                return;
            }

            $resources = $this->resources($hospital);
            Notification::fake();

            DB::transaction(function () use ($resources, $billing, $hospital): void {
                $this->seedRegistrationPayments($resources['patients'], $resources['cashier'], $billing);
                $completedVisits = $this->seedCompletedConsultations($resources, $billing, $hospital);
                $this->seedCurrentQueue($resources, $billing, $hospital);
                $this->seedUpcomingAppointments($resources, $hospital);
                $this->seedAppointmentExceptions($resources);

                $this->command?->info(sprintf(
                    'Created %d completed consultations, including %d completed operations.',
                    $completedVisits,
                    4,
                ));
            }, 3);
        } finally {
            $context->set($previousHospitalId);
        }

        $this->command?->info('Seeded Vision Care with 10 staff, 20 registered patients, paid registration fees, consultations, appointments, operations, and bills.');
    }

    /** @return array<string, mixed> */
    private function resources(Hospital $hospital): array
    {
        $patients = Patient::query()->whereIn('email', self::PATIENT_EMAILS)->orderBy('hospital_number')->get();
        $staff = collect(self::STAFF_EMAILS)
            ->map(fn (string $email): ?User => User::query()->where('email', $email)->first())
            ->all();
        $department = Department::query()->where('name', 'Ophthalmology')->first();
        $financeDepartment = Department::query()->where('name', Department::FINANCE_NAME)->first();
        $consultationTypes = $department
            ? ConsultationType::active()->where('department_id', $department->id)->orderBy('price')->get()
            : collect();
        $services = $department
            ? DepartmentService::query()->where('department_id', $department->id)->where('is_active', true)->get()->keyBy('name')
            : collect();
        $labTests = $department
            ? LabTest::query()->where('department_id', $department->id)->where('is_active', true)->get()->keyBy('name')
            : collect();

        if (
            $patients->count() !== 20
            || collect($staff)->contains(null)
            || ! $department
            || ! $financeDepartment
            || $consultationTypes->count() < 3
            || $services->isEmpty()
            || $labTests->count() < 4
            || ! Department::query()->whereKey($department->id)->where('has_ward', true)->exists() && $hospital->hasModule('inpatient')
        ) {
            throw new RuntimeException('Vision Care is missing its expected patients, staff, consultation types, services, or ward configuration.');
        }

        return [
            'patients' => $patients->values(),
            'staff' => $staff,
            'doctors' => collect([$staff['doctor'], $staff['surgeon'], $staff['optometrist']])->values(),
            'department' => $department,
            'consultationTypes' => $consultationTypes->values(),
            'services' => $services,
            'labTests' => $labTests,
            'receptionist' => $staff['receptionist'],
            'nurse' => $staff['nurse'],
            'labTechnician' => $staff['labTechnician'],
            'theatreNurse' => $staff['theatreNurse'],
            'cashier' => $staff['cashier'],
        ];
    }

    private function migrateDiagnosticsToLaboratory(Hospital $hospital): void
    {
        $department = Department::query()->where('name', 'Ophthalmology')->first();
        $technician = User::query()->where('email', self::STAFF_EMAILS['labTechnician'])->first();
        if (! $department || ! $technician) {
            return;
        }

        $testNames = ['Visual acuity test', 'Refraction test', 'Tonometry', 'OCT scan'];
        DB::transaction(function () use ($department, $technician, $testNames): void {
            $tests = LabTest::query()->where('department_id', $department->id)->whereIn('name', $testNames)->get()->keyBy('name');
            $visits = Visit::query()->where('clinical_notes', 'like', '%'.self::MARKER.'%')->get();

            foreach ($visits as $visit) {
                $orders = ConsultationServiceOrder::query()->where('visit_id', $visit->id)->whereIn('service_name', $testNames)->get();
                foreach ($orders as $order) {
                    $test = $tests->get($order->service_name);
                    if (! $test) {
                        continue;
                    }

                    $request = LabRequest::query()->firstOrCreate(
                        ['visit_id' => $visit->id, 'lab_test_id' => $test->id],
                        ['requested_by' => $order->requested_by, 'status' => WorkStatus::Pending->value],
                    );
                    $item = $order->invoiceItem;
                    if ($item) {
                        $item->forceFill([
                            'category' => 'lab',
                            'description' => $test->name,
                            'billable_type' => $request->getMorphClass(),
                            'billable_id' => $request->id,
                        ])->saveQuietly();
                    }
                    $order->delete();
                    $this->completeDemoLabRequest($request, $visit, $technician);
                }

                foreach (ExternalLabRequest::query()->where('visit_id', $visit->id)->get() as $externalRequest) {
                    $test = $tests->get('OCT scan');
                    if ($test) {
                        $request = LabRequest::query()->firstOrCreate(
                            ['visit_id' => $visit->id, 'lab_test_id' => $test->id],
                            ['requested_by' => $externalRequest->requested_by, 'status' => WorkStatus::Pending->value],
                        );
                        $this->completeDemoLabRequest($request, $visit, $technician);
                        app(BillingService::class)->syncFor($visit);
                    }
                    $externalRequest->delete();
                }
            }
        }, 3);
    }

    private function completeDemoLabRequest(LabRequest $request, Visit $visit, User $technician): void
    {
        if ($visit->status !== VisitStatus::Completed || $request->status === WorkStatus::Completed) {
            return;
        }

        $request->forceFill([
            'status' => WorkStatus::Completed,
            'result' => 'Diagnostic study completed. Findings were documented in the ophthalmology examination and reviewed by the attending doctor.',
            'processed_by' => $technician->id,
            'completed_at' => $visit->closed_at ?? $visit->updated_at,
            'result_reviewed_by' => $visit->doctor_id,
            'result_reviewed_at' => $visit->closed_at ?? $visit->updated_at,
            'result_review_note' => 'Reviewed by the attending ophthalmologist.',
        ])->save();
    }

    /** @param Collection<int, Patient> $patients */
    private function seedRegistrationPayments(Collection $patients, User $cashier, BillingService $billing): void
    {
        foreach ($patients as $index => $patient) {
            $registeredAt = now()->subDays(100 - ($index * 2))->setTime(9, 0);
            $invoice = $billing->registrationInvoiceFor($patient);

            if ($invoice) {
                $items = $invoice->items()->where('category', 'registration')->whereNull('payment_id')->get();
                $this->settleItems($invoice, $items, $cashier, sprintf('VC-REG-%02d', $index + 1), $registeredAt);
                $this->timestampInvoice($invoice, $registeredAt);
            }

            $patient->update(['registration_paid_at' => $patient->registration_paid_at ?? $registeredAt]);
            $patient->forceFill(['created_at' => $registeredAt, 'updated_at' => $registeredAt])->saveQuietly();
        }
    }

    /** @param array<string, mixed> $resources */
    private function seedCompletedConsultations(array $resources, BillingService $billing, Hospital $hospital): int
    {
        $cases = [
            ['Blurred vision and glare while driving at night', 'Age-related cataract, right eye, affecting daily activities.', 'Cataract extraction with intraocular lens implantation', 'right', 'Cataract surgery', 'right cataract extraction'],
            ['Gradual painless reduction in vision in both eyes', 'Bilateral age-related cataracts, left eye more symptomatic.', 'Cataract extraction with intraocular lens implantation', 'left', 'Cataract surgery', 'left cataract extraction'],
            ['Persistent foreign body sensation and growth on the eye', 'Nasal pterygium, right eye, with induced astigmatism.', 'Pterygium excision with conjunctival graft', 'right', 'Minor eye procedure', 'right pterygium excision'],
            ['Reduced distance vision and difficulty reading road signs', 'Visually significant cataract, left eye.', 'Cataract extraction with intraocular lens implantation', 'left', 'Cataract surgery', 'left cataract extraction'],
            ['Routine follow-up after eye surgery', 'Stable pseudophakia with improving visual acuity.', null, null, 'Tonometry', null],
            ['Intermittent flashes and new floaters in the right eye', 'Posterior vitreous detachment; retina attached on dilated examination.', null, null, 'OCT scan', null],
            ['Headaches and eyestrain after prolonged screen use', 'Refractive error with accommodative eyestrain.', null, null, 'Refraction test', null],
            ['Blurred near vision and difficulty reading small print', 'Presbyopia; near addition prescribed.', null, null, 'Spectacle fitting', null],
            ['Itchy, watery eyes during the dry season', 'Allergic conjunctivitis without corneal involvement.', null, null, 'Visual acuity test', null],
            ['Monitoring visit for diabetic eye disease', 'Mild non-proliferative diabetic retinopathy; no macular oedema.', null, null, 'OCT scan', null],
        ];

        foreach ($cases as $index => [$complaint, $diagnosis, $procedure, $eye, $serviceName, $operationLabel]) {
            $patient = $resources['patients'][$index];
            $doctor = $resources['doctors'][$index % $resources['doctors']->count()];
            $checkedInAt = now()->subDays(45 - ($index * 3))->setTime(8 + ($index % 4), 0);
            $consultationType = $resources['consultationTypes'][$index % $resources['consultationTypes']->count()];
            $appointment = Appointment::create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'type' => 'consultation',
                'scheduled_at' => $checkedInAt,
                'reason' => $complaint,
                'status' => AppointmentStatus::Completed,
                'created_by' => $resources['receptionist']->id,
                'created_at' => $checkedInAt->copy()->subDays(3),
                'updated_at' => $checkedInAt->copy()->addHours(2),
            ]);

            $visit = Visit::create([
                'patient_id' => $patient->id,
                'appointment_id' => $appointment->id,
                'doctor_id' => $doctor->id,
                'department_id' => $resources['department']->id,
                'consultation_type_id' => $consultationType->id,
                'type' => 'consultation',
                'status' => VisitStatus::Completed,
                'complaint' => $complaint,
                'diagnosis' => $diagnosis,
                'clinical_notes' => self::MARKER.' Specialist ophthalmology consultation. Examination, diagnosis, counselling, and follow-up plan documented.',
                'patient_visible_note' => 'Your eye examination has been completed. Please follow the care plan and attend the recommended review.',
                'checked_in_at' => $checkedInAt,
                'triaged_at' => $checkedInAt->copy()->addMinutes(12),
                'consulted_at' => $checkedInAt->copy()->addMinutes(30),
                'closed_at' => $checkedInAt->copy()->addHours($procedure ? 48 : 2),
                'created_at' => $checkedInAt,
                'updated_at' => $checkedInAt->copy()->addHours($procedure ? 48 : 2),
            ]);

            $this->recordVitals($visit, $resources['nurse'], $index, $checkedInAt->copy()->addMinutes(12));
            $this->recordEyeExamination($visit, $doctor, $diagnosis, $index, $checkedInAt->copy()->addMinutes(40));
            if (isset($resources['services'][$serviceName])) {
                $this->orderService($visit, $resources['services'][$serviceName], $doctor);
            } elseif (isset($resources['labTests'][$serviceName])) {
                $this->requestDemoLabTest($visit, $resources['labTests'][$serviceName], $doctor, $resources['labTechnician']);
            }

            if ($procedure) {
                $admission = $hospital->hasModule('inpatient')
                    ? $this->createDischargedAdmission($visit, $patient, $resources, $diagnosis, $checkedInAt)
                    : null;
                $this->recordCompletedSurgery($visit, $patient, $doctor, $resources['staff']['surgeon'], $resources['theatreNurse'], $procedure, $eye, $operationLabel, $admission, $checkedInAt, $index);
            }

            if (! $hospital->hasModule('laboratory') && in_array($index, [1, 5, 9], true)) {
                $visit->externalLabRequests()->create([
                    'requested_by' => $doctor->id,
                    'facility_name' => ['Lagos Diagnostic Centre', 'Ikeja Specialist Laboratories', 'Vision Diagnostics Lagos'][$index === 1 ? 0 : ($index === 5 ? 1 : 2)],
                    'investigations' => $index === 5 ? 'OCT macula and dilated retinal imaging' : 'OCT macula and fundus photography',
                    'clinical_notes' => 'Please perform the listed studies and send the report to the referring ophthalmologist.',
                    'created_at' => $checkedInAt->copy()->addMinutes(45),
                    'updated_at' => $checkedInAt->copy()->addMinutes(45),
                ]);
            }

            if (in_array($index, [0, 4, 6], true)) {
                $this->recordExternalPrescription($visit, $doctor, $index);
            }

            $invoice = $billing->syncFor($visit);
            $this->settleItems(
                $invoice,
                $invoice->items()->get(),
                $resources['cashier'],
                sprintf('VC-VISIT-%02d', $index + 1),
                $checkedInAt->copy()->addMinutes(55),
            );
            $this->timestampInvoice($invoice, $checkedInAt);
        }

        return count($cases);
    }

    /** @param array<string, mixed> $resources */
    private function seedCurrentQueue(array $resources, BillingService $billing, Hospital $hospital): void
    {
        $statuses = [VisitStatus::WaitingTriage, VisitStatus::WaitingDoctor, VisitStatus::WaitingDoctor, VisitStatus::InConsultation, VisitStatus::InConsultation];
        $complaints = [
            'Sudden blurred vision in the left eye since yesterday',
            'Follow-up for raised intraocular pressure',
            'New spectacle prescription and distance blur',
            'Progressive glare and difficulty reading',
            'Post-operative review after cataract extraction',
        ];

        foreach ($statuses as $index => $status) {
            $patientIndex = 10 + $index;
            $patient = $resources['patients'][$patientIndex];
            $doctor = $resources['doctors'][$index % $resources['doctors']->count()];
            $checkedInAt = now()->subMinutes(75 - ($index * 12));
            $appointment = Appointment::create([
                'patient_id' => $patient->id,
                'doctor_id' => $doctor->id,
                'type' => 'consultation',
                'scheduled_at' => $checkedInAt->copy()->subMinutes(20),
                'reason' => $complaints[$index],
                'status' => AppointmentStatus::CheckedIn,
                'created_by' => $resources['receptionist']->id,
            ]);

            $visit = Visit::create([
                'patient_id' => $patient->id,
                'appointment_id' => $appointment->id,
                'doctor_id' => $status === VisitStatus::WaitingTriage ? null : $doctor->id,
                'department_id' => $resources['department']->id,
                'consultation_type_id' => $resources['consultationTypes'][$index % $resources['consultationTypes']->count()]->id,
                'type' => 'consultation',
                'status' => $status,
                'complaint' => $complaints[$index],
                'clinical_notes' => self::MARKER.' Active ophthalmology clinic queue example.',
                'checked_in_at' => $checkedInAt,
                'triaged_at' => $status === VisitStatus::WaitingTriage ? null : $checkedInAt->copy()->addMinutes(10),
                'consulted_at' => $status === VisitStatus::InConsultation ? $checkedInAt->copy()->addMinutes(25) : null,
            ]);

            if ($status !== VisitStatus::WaitingTriage) {
                $this->recordVitals($visit, $resources['nurse'], 20 + $index, $checkedInAt->copy()->addMinutes(10));
            }

            if ($status === VisitStatus::InConsultation && $index === 4) {
                $this->recordEyeExamination($visit, $doctor, 'Post-operative cataract review in progress.', $index, now());
                SurgeryBooking::create([
                    'visit_id' => $visit->id,
                    'patient_id' => $patient->id,
                    'surgeon_id' => $resources['staff']['surgeon']->id,
                    'booked_by' => $doctor->id,
                    'procedure_name' => 'YAG laser capsulotomy assessment',
                    'eye' => 'left',
                    'scheduled_at' => now()->addDays(7)->setTime(10, 0),
                    'status' => 'booked',
                ]);
            }

            if ($status === VisitStatus::InConsultation && $index === 3 && isset($resources['labTests']['OCT scan'])) {
                $this->requestDemoLabTest($visit, $resources['labTests']['OCT scan'], $doctor, $resources['labTechnician'], false);
            }

            if ($status === VisitStatus::InConsultation && $index === 4) {
                $this->recordExternalPrescription($visit, $doctor, 4);
            }

            $invoice = $billing->syncFor($visit);
            if (in_array($index, [1, 3], true)) {
                $this->settleItems(
                    $invoice,
                    $invoice->items()->where('category', 'consultation')->get(),
                    $resources['cashier'],
                    sprintf('VC-CURRENT-%02d', $index + 1),
                    $checkedInAt->copy()->addMinutes(8),
                );
            }
        }
    }

    /** @param array<string, mixed> $resources */
    private function seedUpcomingAppointments(array $resources, Hospital $hospital): void
    {
        if (! $hospital->hasModule('appointments')) {
            return;
        }

        $reasons = [
            'Comprehensive eye examination',
            'Cataract assessment and surgical counselling',
            'Glaucoma pressure review',
            'Retinal imaging follow-up',
            'Post-operative cataract review',
        ];

        foreach ($reasons as $index => $reason) {
            $doctor = $resources['doctors'][$index % $resources['doctors']->count()];
            Appointment::create([
                'patient_id' => $resources['patients'][15 + $index]->id,
                'doctor_id' => $doctor->id,
                'type' => 'consultation',
                'scheduled_at' => now()->addDays($index + 1)->setTime(9 + $index, 0),
                'reason' => $reason,
                'status' => AppointmentStatus::Scheduled,
                'created_by' => $resources['staff']['appointmentsClerk']->id,
            ]);
        }
    }

    /** @param array<string, mixed> $resources */
    private function seedAppointmentExceptions(array $resources): void
    {
        foreach ([
            [15, AppointmentStatus::NoShow, 'Comprehensive eye examination', now()->subDays(12)->setTime(10, 0)],
            [16, AppointmentStatus::Cancelled, 'Cataract assessment', now()->subDays(5)->setTime(11, 0)],
        ] as [$patientIndex, $status, $reason, $scheduledAt]) {
            Appointment::create([
                'patient_id' => $resources['patients'][$patientIndex]->id,
                'doctor_id' => $resources['doctors'][$patientIndex % $resources['doctors']->count()]->id,
                'type' => 'consultation',
                'scheduled_at' => $scheduledAt,
                'reason' => $reason,
                'status' => $status,
                'created_by' => $resources['receptionist']->id,
                'created_at' => $scheduledAt->copy()->subDays(4),
                'updated_at' => $scheduledAt->copy()->addMinutes(30),
            ]);
        }
    }

    private function createDischargedAdmission(
        Visit $visit,
        Patient $patient,
        array $resources,
        string $diagnosis,
        Carbon $checkedInAt,
    ): Admission {
        $admittedAt = $checkedInAt->copy()->addHour();
        $dischargedAt = $checkedInAt->copy()->addDays(2);
        $admission = Admission::create([
            'visit_id' => $visit->id,
            'patient_id' => $patient->id,
            'department_id' => $resources['department']->id,
            'attending_doctor_id' => $visit->doctor_id,
            'admitted_by' => $visit->doctor_id,
            'status' => AdmissionStatus::Discharged,
            'admitted_at' => $admittedAt,
            'admission_reason' => 'Planned ophthalmic surgery and post-operative observation.',
            'admission_diagnosis' => $diagnosis,
            'initial_treatment_plan' => 'Complete pre-operative checks, perform the planned eye operation, and monitor recovery.',
            'expected_discharge_date' => $dischargedAt->toDateString(),
            'discharged_by' => $visit->doctor_id,
            'discharged_at' => $dischargedAt,
            'discharge_diagnosis' => $diagnosis.' Operation completed without complication.',
            'discharge_summary' => 'Post-operative observations were stable. The patient was discharged with follow-up instructions.',
            'discharge_medications' => 'Use the externally supplied eye drops as directed on the prescription.',
            'follow_up_instructions' => 'Return to the eye clinic in one week or earlier if pain or vision worsens.',
            'patient_discharge_instructions' => 'Keep the eye shield in place overnight and avoid rubbing the operated eye.',
            'created_at' => $admittedAt,
            'updated_at' => $dischargedAt,
        ]);
        $admission->update(['admission_number' => 'ADM-VC-'.str_pad((string) $admission->id, 6, '0', STR_PAD_LEFT)]);

        return $admission;
    }

    private function recordCompletedSurgery(
        Visit $visit,
        Patient $patient,
        User $doctor,
        User $surgeon,
        User $theatreNurse,
        string $procedure,
        string $eye,
        string $operationLabel,
        ?Admission $admission,
        Carbon $checkedInAt,
        int $index,
    ): void {
        $preoperativeAt = $checkedInAt->copy()->addHours(2);
        $startedAt = $checkedInAt->copy()->addHours(3);
        $completedAt = $checkedInAt->copy()->addHours(5);
        $booking = SurgeryBooking::create([
            'visit_id' => $visit->id,
            'patient_id' => $patient->id,
            'admission_id' => $admission?->id,
            'surgeon_id' => $surgeon->id,
            'booked_by' => $doctor->id,
            'procedure_name' => $procedure,
            'eye' => $eye,
            'scheduled_at' => $startedAt,
            'status' => 'completed',
            'preoperative_assessment' => 'Identity, consent, operative eye, allergies, and biometry were confirmed.',
            'preoperative_completed_by' => $doctor->id,
            'preoperative_completed_at' => $preoperativeAt,
            'surgery_started_by' => $surgeon->id,
            'surgery_started_at' => $startedAt,
            'operation_notes' => ucfirst($operationLabel).' performed as planned. Correct patient, procedure, and operative eye were confirmed before start.',
            'postoperative_notes' => 'Stable recovery. Eye shield applied and post-operative instructions explained.',
            'postoperative_completed_by' => $theatreNurse->id,
            'postoperative_completed_at' => $completedAt,
            'follow_up_date' => $checkedInAt->copy()->addDays(7 + $index)->toDateString(),
            'created_at' => $checkedInAt->copy()->addMinutes(45),
            'updated_at' => $completedAt,
        ]);
        $booking->forceFill(['updated_at' => $completedAt])->saveQuietly();
    }

    private function recordVitals(Visit $visit, User $nurse, int $number, Carbon $recordedAt): void
    {
        $visit->vitals()->create([
            'recorded_by' => $nurse->id,
            'temperature' => 36.5 + (($number % 4) * 0.2),
            'pulse' => 70 + ($number % 24),
            'respiratory_rate' => 15 + ($number % 4),
            'bp_systolic' => 112 + ($number % 24),
            'bp_diastolic' => 70 + ($number % 14),
            'spo2' => 97 + ($number % 3),
            'weight' => 58 + ($number % 27),
            'height' => 157 + ($number % 20),
            'notes' => 'Routine ophthalmology clinic observations recorded before consultation.',
            'created_at' => $recordedAt,
            'updated_at' => $recordedAt,
        ]);
    }

    private function recordEyeExamination(Visit $visit, User $doctor, string $diagnosis, int $number, Carbon $recordedAt): void
    {
        EyeClinicRecord::create([
            'visit_id' => $visit->id,
            'recorded_by' => $doctor->id,
            'presenting_complaint' => $visit->complaint,
            'visual_acuity_right' => $number % 2 === 0 ? '6/9' : '6/12',
            'visual_acuity_left' => $number % 3 === 0 ? '6/18' : '6/9',
            'intraocular_pressure_right' => (string) (14 + ($number % 5)),
            'intraocular_pressure_left' => (string) (15 + ($number % 4)),
            'diagnosis' => $diagnosis,
            'clinical_notes' => 'Anterior segment and fundus examined. Findings and treatment plan discussed with the patient.',
            'glasses_prescribed' => $number % 3 === 0,
            'right_sphere' => $number % 3 === 0 ? '-1.00' : null,
            'right_cylinder' => $number % 3 === 0 ? '-0.50' : null,
            'right_axis' => $number % 3 === 0 ? '90' : null,
            'left_sphere' => $number % 3 === 0 ? '-0.75' : null,
            'left_cylinder' => $number % 3 === 0 ? '-0.25' : null,
            'left_axis' => $number % 3 === 0 ? '85' : null,
            'near_addition' => $number % 3 === 0 ? '+1.50' : null,
            'glasses_status' => $number % 3 === 0 ? 'prescribed' : 'not_required',
            'glasses_notes' => $number % 3 === 0 ? 'Collect spectacles from the optical desk after fitting.' : null,
            'created_at' => $recordedAt,
            'updated_at' => $recordedAt,
        ]);
    }

    private function orderService(Visit $visit, DepartmentService $service, User $doctor): ConsultationServiceOrder
    {
        return $visit->consultationServiceOrders()->create([
            'department_service_id' => $service->id,
            'requested_by' => $doctor->id,
            'service_name' => $service->name,
            'category' => $service->category,
            'quantity' => 1,
            'unit_price' => $service->price,
        ]);
    }

    private function requestDemoLabTest(Visit $visit, LabTest $test, User $doctor, User $technician, bool $completed = true): LabRequest
    {
        $request = LabRequest::query()->firstOrCreate(
            ['visit_id' => $visit->id, 'lab_test_id' => $test->id],
            ['requested_by' => $doctor->id, 'status' => WorkStatus::Pending->value],
        );
        if ($completed) {
            $this->completeDemoLabRequest($request, $visit, $technician);
        }

        return $request;
    }

    private function recordExternalPrescription(Visit $visit, User $doctor, int $index): void
    {
        $prescriptionDetails = [
            ['Lubricating eye drops 0.5%', '1 drop in each eye', 'Four times daily', '14 days', 'Use preservative-free drops and leave five minutes between eye medicines.'],
            ['Olopatadine eye drops 0.1%', '1 drop in each affected eye', 'Twice daily', '7 days', 'Do not touch the dropper tip to the eye.'],
            ['Prednisolone acetate eye drops 1%', '1 drop in the operated eye', 'Four times daily', '7 days', 'Taper only as instructed at the post-operative review.'],
        ][$index % 3];

        Prescription::create([
            'visit_id' => $visit->id,
            'drug_id' => null,
            'medication_name' => $prescriptionDetails[0],
            'fulfillment_mode' => 'external',
            'prescribed_by' => $doctor->id,
            'dosage' => $prescriptionDetails[1],
            'frequency' => $prescriptionDetails[2],
            'duration' => $prescriptionDetails[3],
            'quantity' => 1,
            'dispensable_quantity' => 1,
            'instructions' => $prescriptionDetails[4],
            'status' => 'pending',
        ]);
    }

    /** @param Collection<int, Model> $items */
    private function settleItems(Invoice $invoice, Collection $items, User $cashier, string $reference, Carbon $paidAt): void
    {
        $items = $items->whereNull('payment_id')->where('total', '>', 0);
        $amount = (float) $items->sum('total');
        if ($items->isEmpty() || $amount <= 0) {
            return;
        }

        $payment = $invoice->payments()->create([
            'amount' => $amount,
            'method' => ['cash', 'transfer', 'pos'][$invoice->id % 3],
            'reference' => 'VC-DEMO-'.$reference,
            'received_by' => $cashier->id,
            'created_at' => $paidAt,
            'updated_at' => $paidAt,
        ]);
        $invoice->items()->whereIn('id', $items->modelKeys())->update(['payment_id' => $payment->id]);
        $invoice->recalculate();
    }

    private function timestampInvoice(Invoice $invoice, Carbon $invoiceAt): void
    {
        $invoice->forceFill(['created_at' => $invoiceAt, 'updated_at' => $invoiceAt])->saveQuietly();
        $invoice->items()->update(['created_at' => $invoiceAt, 'updated_at' => $invoiceAt]);
    }
}
