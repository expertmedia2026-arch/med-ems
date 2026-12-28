<?php

use App\Http\Controllers\AdmissionController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ConsultationController;
use App\Http\Controllers\ConsultationOrderController;
use App\Http\Controllers\ConsultationTypeController;
use App\Http\Controllers\CsvTransferController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DepartmentInventoryController;
use App\Http\Controllers\DepartmentServiceController;
use App\Http\Controllers\DoctorAvailabilityController;
use App\Http\Controllers\DrugController;
use App\Http\Controllers\EmergencyController;
use App\Http\Controllers\EmergencyPharmacyController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\GeneralReportController;
use App\Http\Controllers\GlobalAdmin\HospitalOnboardingController;
use App\Http\Controllers\GlobalAdmin\PlatformAdminController;
use App\Http\Controllers\GlobalAdmin\ProfileController as GlobalAdminProfileController;
use App\Http\Controllers\HospitalPaymentAccountController;
use App\Http\Controllers\HospitalWorkflowSettingsController;
use App\Http\Controllers\InvitationAcceptController;
use App\Http\Controllers\LabAttachmentController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\LabReferralController;
use App\Http\Controllers\LabRequestController;
use App\Http\Controllers\LabTestController;
use App\Http\Controllers\MaternityController;
use App\Http\Controllers\MortuaryController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NurseRosterController;
use App\Http\Controllers\NursingAdministrationController;
use App\Http\Controllers\OphthalmologyController;
use App\Http\Controllers\PatientController;
use App\Http\Controllers\PatientMediaController;
use App\Http\Controllers\PatientPortalController;
use App\Http\Controllers\PaystackWebhookController;
use App\Http\Controllers\PharmacyController;
use App\Http\Controllers\PlatformFeeController;
use App\Http\Controllers\PortalAppointmentController;
use App\Http\Controllers\PortalController;
use App\Http\Controllers\PortalInvitationAcceptController;
use App\Http\Controllers\PortalInvoiceController;
use App\Http\Controllers\PortalVisitController;
use App\Http\Controllers\PrescriptionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StaffInvitationController;
use App\Http\Controllers\StandalonePharmacySaleController;
use App\Http\Controllers\TriageController;
use App\Http\Controllers\VisitController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('patients/{patient}/photo', [PatientMediaController::class, 'photo'])
    ->middleware(['auth', 'auth.session', 'active', 'hospital'])
    ->name('patients.photo');

// Platform administration is intentionally outside hospital context: these
// users provision tenants and must never inherit a hospital's global scopes.
Route::middleware(['auth', 'auth.session', 'active', 'global.admin'])
    ->prefix('global-admin')->name('global-admin.')
    ->group(function () {
        Route::get('/', [HospitalOnboardingController::class, 'dashboard'])->name('dashboard');
        Route::get('hospitals', [HospitalOnboardingController::class, 'index'])->name('hospitals.index');
        Route::get('hospitals/create', [HospitalOnboardingController::class, 'create'])->name('hospitals.create');
        Route::post('hospitals', [HospitalOnboardingController::class, 'store'])->name('hospitals.store');
        Route::get('configuration', [HospitalOnboardingController::class, 'configuration'])->name('configuration');
        Route::get('platform-fees', [PlatformFeeController::class, 'globalIndex'])->name('platform-fees.index');
        Route::get('platform-fees/{hospital}', [PlatformFeeController::class, 'globalShow'])->whereNumber('hospital')->name('platform-fees.show');
        Route::post('platform-fees/{hospital}/remittances', [PlatformFeeController::class, 'storeRemittance'])
            ->whereNumber('hospital')->name('platform-fees.remittances.store');
        Route::get('profile', [GlobalAdminProfileController::class, 'edit'])->name('profile.edit');
        Route::put('profile', [GlobalAdminProfileController::class, 'update'])->name('profile.update');
        Route::put('profile/password', [GlobalAdminProfileController::class, 'updatePassword'])->name('profile.password');
        Route::get('hospitals/{hospital}/edit', [HospitalOnboardingController::class, 'edit'])->whereNumber('hospital')->name('hospitals.edit');
        Route::put('hospitals/{hospital}', [HospitalOnboardingController::class, 'update'])->whereNumber('hospital')->name('hospitals.update');
        Route::patch('hospitals/{hospital}/toggle', [HospitalOnboardingController::class, 'toggle'])->whereNumber('hospital')->name('hospitals.toggle');
    });

Route::middleware(['auth', 'auth.session', 'active', 'global.admin', 'global.super-admin'])
    ->prefix('global-admin')->name('global-admin.')
    ->group(function () {
        Route::post('hospitals/{hospital}/admins', [HospitalOnboardingController::class, 'storeHospitalAdmin'])
            ->whereNumber('hospital')->name('hospitals.admins.store');
        Route::get('admins', [PlatformAdminController::class, 'index'])->name('admins.index');
        Route::post('admins', [PlatformAdminController::class, 'store'])->name('admins.store');
        Route::patch('admins/{user}/toggle', [PlatformAdminController::class, 'toggle'])
            ->whereNumber('user')->name('admins.toggle');
    });

// Payment gateway notifications (no login, no CSRF; protected by the gateway's signature)
Route::post('webhooks/paystack', PaystackWebhookController::class)->name('webhooks.paystack');

// Invitation links (opened by people who are not logged in)
Route::middleware('guest')->group(function () {
    Route::prefix('invitations')->name('invitations.')->group(function () {
        Route::get('{token}', [InvitationAcceptController::class, 'show'])->name('accept');
        Route::post('{token}', [InvitationAcceptController::class, 'store'])->name('accept.store');
    });

    Route::prefix('portal/invitations')->name('portal.invitations.')->group(function () {
        Route::get('{token}', [PortalInvitationAcceptController::class, 'show'])->name('accept');
        Route::post('{token}', [PortalInvitationAcceptController::class, 'store'])->name('accept.store');
    });
});

// ---------------- Patient portal ----------------
Route::middleware(['auth', 'auth.session', 'active'])->group(function () {
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/latest', [NotificationController::class, 'latest'])->name('notifications.latest');
    Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
});

Route::middleware(['auth', 'auth.session', 'active', 'hospital', 'role:patient', 'module:patient_portal'])->prefix('portal')->name('portal.')->group(function () {
    Route::get('/', [PortalController::class, 'home'])->name('home');
    Route::view('settings', 'portal.settings')->name('settings');

    // Visit history
    Route::get('visits', [PortalVisitController::class, 'index'])->name('visits.index');
    Route::get('visits/{visit}', [PortalVisitController::class, 'show'])->whereNumber('visit')->name('visits.show');
    Route::get('visits/{visit}/lab-report', [PortalVisitController::class, 'labReport'])->whereNumber('visit')->name('visits.lab-report');
    Route::get('attachments/{attachment}', [PortalVisitController::class, 'attachment'])->whereNumber('attachment')->name('attachments.show');

    // Appointments
    Route::get('appointments', [PortalAppointmentController::class, 'index'])->middleware('module:appointments')->name('appointments.index');
    Route::get('appointments/create', [PortalAppointmentController::class, 'create'])->middleware('module:appointments')->name('appointments.create');
    Route::post('appointments', [PortalAppointmentController::class, 'store'])->middleware('module:appointments')->name('appointments.store');
    Route::patch('appointments/{appointment}/cancel', [PortalAppointmentController::class, 'cancel'])->middleware('module:appointments')->whereNumber('appointment')->name('appointments.cancel');

    // Invoices and online payment
    Route::get('invoices', [PortalInvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/{invoice}', [PortalInvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
    Route::post('invoices/{invoice}/pay', [PortalInvoiceController::class, 'pay'])->middleware('module:online_payments')->whereNumber('invoice')->name('invoices.pay');
    Route::get('payments/callback', [PortalInvoiceController::class, 'callback'])->middleware('module:online_payments')->name('payments.callback');
    Route::get('payments/{payment}/receipt', [PortalInvoiceController::class, 'receipt'])->middleware('module:online_payments')->whereNumber('payment')->name('payments.receipt');
});

// ---------------- Staff ----------------
Route::middleware(['auth', 'auth.session', 'active', 'hospital', 'staff'])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::middleware(['role:admin,mortuary_attendant', 'module:mortuary'])->prefix('mortuary')->name('mortuary.')->group(function () {
        Route::get('/', [MortuaryController::class, 'index'])->name('index');
        Route::post('walk-in', [MortuaryController::class, 'storeWalkIn'])->name('walk-in.store');
        Route::get('{mortuaryCase}', [MortuaryController::class, 'show'])->whereNumber('mortuaryCase')->name('show');
        Route::post('{mortuaryCase}/receive', [MortuaryController::class, 'receive'])->whereNumber('mortuaryCase')->name('receive');
        Route::post('{mortuaryCase}/move', [MortuaryController::class, 'move'])->whereNumber('mortuaryCase')->name('move');
        Route::post('{mortuaryCase}/release', [MortuaryController::class, 'release'])->whereNumber('mortuaryCase')->name('release');
    });

    Route::middleware(['role:admin,receptionist,nurse,doctor', 'module:emergency'])->group(function () {
        Route::get('emergency', [EmergencyController::class, 'index'])->name('emergency.index');
        Route::post('emergency/patients/{patient}', [EmergencyController::class, 'store'])
            ->middleware('role:admin,receptionist,nurse')->name('emergency.store');
        Route::post('emergency/unidentified', [EmergencyController::class, 'storeUnidentified'])
            ->middleware('role:admin,receptionist,nurse')->name('emergency.unidentified.store');
        Route::post('emergency/visits/{visit}/brought-in-dead/confirm', [EmergencyController::class, 'confirmBroughtInDead'])
            ->middleware('role:doctor')->whereNumber('visit')->name('emergency.brought-in-dead.confirm');
        Route::post('emergency/visits/{visit}/brought-in-dead/death-certificate', [EmergencyController::class, 'issueBroughtInDeadCertificate'])
            ->middleware('role:doctor')->whereNumber('visit')->name('emergency.brought-in-dead.certificate.issue');
        Route::get('emergency/visits/{visit}/brought-in-dead/death-certificate', [EmergencyController::class, 'downloadBroughtInDeadCertificate'])
            ->middleware('role:admin,doctor')->whereNumber('visit')->name('emergency.brought-in-dead.certificate.download');
        Route::post('emergency/visits/{visit}/notes', [EmergencyController::class, 'addProgressNote'])
            ->middleware('role:doctor,nurse')->whereNumber('visit')->name('emergency.notes.store');
        Route::post('emergency/mortuary/{mortuaryCase}/receive', [EmergencyController::class, 'receiveMortuaryCase'])
            ->middleware(['role:admin,nurse', 'module:mortuary'])->whereNumber('mortuaryCase')->name('emergency.mortuary.receive');
    });

    Route::middleware(['module:emergency', 'module:pharmacy', 'module:emergency_pharmacy'])->group(function () {
        Route::get('emergency/pharmacy', [EmergencyPharmacyController::class, 'index'])->name('emergency.pharmacy.index');
        Route::post('emergency/pharmacy/items', [EmergencyPharmacyController::class, 'storeItem'])->name('emergency.pharmacy.items.store');
        Route::put('emergency/pharmacy/items/{emergencyPharmacyItem}', [EmergencyPharmacyController::class, 'update'])->whereNumber('emergencyPharmacyItem')->name('emergency.pharmacy.items.update');
        Route::post('emergency/pharmacy/items/{emergencyPharmacyItem}/restock', [EmergencyPharmacyController::class, 'restock'])->name('emergency.pharmacy.items.restock');
        Route::patch('emergency/pharmacy/items/{emergencyPharmacyItem}/status', [EmergencyPharmacyController::class, 'toggle'])->name('emergency.pharmacy.items.status');
        Route::post('emergency/visits/{visit}/items-used', [EmergencyPharmacyController::class, 'recordUse'])
            ->middleware('role:admin,nurse,doctor')->whereNumber('visit')->name('emergency.items-used.store');
    });

    Route::get('data/{dataset}/export', [CsvTransferController::class, 'export'])->name('data.export');
    Route::post('data/{dataset}/import', [CsvTransferController::class, 'import'])->name('data.import');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::middleware(['role:doctor', 'module:appointments'])->prefix('doctor')->name('doctor.')->group(function () {
        Route::get('availability', [DoctorAvailabilityController::class, 'index'])->name('availability.index');
        Route::post('availability', [DoctorAvailabilityController::class, 'store'])->name('availability.store');
        Route::delete('availability/{doctorAvailability}', [DoctorAvailabilityController::class, 'destroy'])->name('availability.destroy');
    });

    // Admin and chief accountant may view staff; writes remain admin-only.
    Route::middleware('role:admin,chief_accountant')->get('staff', [StaffController::class, 'index'])->name('staff.index');

    // Admin: staff management and hospital settings
    Route::middleware('role:admin')->group(function () {
        Route::get('platform-fees', [PlatformFeeController::class, 'hospitalIndex'])->name('platform-fees.index');
        Route::get('settings/admission-workflow', [HospitalWorkflowSettingsController::class, 'edit'])->name('settings.admission-workflow');
        Route::put('settings/admission-workflow', [HospitalWorkflowSettingsController::class, 'update'])->name('settings.admission-workflow.update');
        Route::resource('departments', DepartmentController::class)->except('show');
        Route::resource('department-services', DepartmentServiceController::class)->except(['show', 'destroy']);
        Route::resource('consultation-types', ConsultationTypeController::class)->except(['show', 'destroy']);

        Route::prefix('staff')->name('staff.')->group(function () {
            Route::get('create', [StaffController::class, 'create'])->name('create');
            Route::post('/', [StaffController::class, 'store'])->name('store');

            // Invitations (before {staff} routes)
            Route::get('invite', [StaffInvitationController::class, 'create'])->name('invite');
            Route::post('invite', [StaffInvitationController::class, 'store'])->name('invite.store');
            Route::post('invitations/{invitation}/resend', [StaffInvitationController::class, 'resend'])->name('invitations.resend');
            Route::delete('invitations/{invitation}', [StaffInvitationController::class, 'destroy'])->name('invitations.destroy');

            Route::get('{staff}/edit', [StaffController::class, 'edit'])->name('edit');
            Route::put('{staff}', [StaffController::class, 'update'])->name('update');
            Route::patch('{staff}/toggle', [StaffController::class, 'toggle'])->name('toggle');
        });

        Route::get('settings/hospital', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings/hospital', [SettingsController::class, 'update'])->name('settings.update');
        Route::get('settings/hospital/{section}', [SettingsController::class, 'edit'])
            ->whereIn('section', ['basic', 'payments', 'branding'])->name('settings.section');
        Route::put('settings/hospital/{section}', [SettingsController::class, 'update'])
            ->whereIn('section', ['basic', 'payments', 'branding'])->name('settings.update.section');
        Route::get('settings/payment-account', [SettingsController::class, 'paymentAccount'])->middleware('module:online_payments')->name('settings.payment-account');
        Route::get('settings/paystack/banks', [HospitalPaymentAccountController::class, 'banks'])->middleware('module:online_payments')->name('settings.paystack.banks');
        Route::get('settings/paystack/resolve-account', [HospitalPaymentAccountController::class, 'resolve'])->middleware('module:online_payments')->name('settings.paystack.resolve-account');
        Route::post('settings/paystack/settlement-account', [HospitalPaymentAccountController::class, 'store'])->middleware('module:online_payments')->name('settings.paystack.settlement-account.store');
    });

    // Front desk: register, edit, book, check in (defined first so /patients/create isn't read as {patient})
    Route::middleware('role:admin,receptionist')->group(function () {
        Route::get('patients/create', [PatientController::class, 'create'])->name('patients.create');
        Route::post('patients', [PatientController::class, 'store'])->name('patients.store');
        Route::get('patients/{patient}/edit', [PatientController::class, 'edit'])->name('patients.edit');
        Route::put('patients/{patient}', [PatientController::class, 'update'])->name('patients.update');
        Route::get('patients/{patient}/card', [PatientController::class, 'card'])->middleware('module:patient_id_card')->name('patients.card');
        Route::post('patients/{patient}/check-in', [VisitController::class, 'walkIn'])->name('patients.check-in');
        Route::post('patients/{patient}/portal-invite', [PatientPortalController::class, 'invite'])->middleware('module:patient_portal')->name('patients.portal-invite');

        Route::get('appointments/create', [AppointmentController::class, 'create'])->middleware('module:appointments')->name('appointments.create');
        Route::post('appointments', [AppointmentController::class, 'store'])->middleware('module:appointments')->name('appointments.store');
        Route::patch('appointments/{appointment}/doctor', [AppointmentController::class, 'reassignDoctor'])->middleware('module:appointments')->whereNumber('appointment')->name('appointments.reassign-doctor');
        Route::patch('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->middleware('module:appointments')->name('appointments.cancel');
        Route::post('appointments/{appointment}/check-in', [VisitController::class, 'fromAppointment'])->middleware('module:appointments')->name('appointments.check-in');
    });

    // Read access
    Route::middleware('role:admin,receptionist,nurse,doctor')->group(function () {
        Route::get('patients', [PatientController::class, 'index'])->name('patients.index');
        Route::get('patients/{patient}', [PatientController::class, 'show'])->name('patients.show');
        Route::get('settings/administrator-signature', [PatientMediaController::class, 'administratorSignature'])->name('settings.administrator-signature');
    });

    Route::get('appointments', [AppointmentController::class, 'index'])
        ->middleware(['role:admin,receptionist,doctor', 'module:appointments'])
        ->name('appointments.index');

    Route::get('appointments/{appointment}', [AppointmentController::class, 'show'])
        ->middleware(['role:admin,doctor', 'module:appointments'])
        ->name('appointments.show');

    // Read-only completed consultation details are available to administrators and doctors in the same hospital.
    Route::get('consultations/history/{visit}', [ConsultationController::class, 'history'])
        ->middleware('role:admin,doctor')
        ->name('consultations.history');

    Route::middleware(['role:admin,doctor,nurse', 'module:inpatient'])->prefix('admissions')->name('admissions.')->group(function () {
        Route::get('/', [AdmissionController::class, 'index'])->name('index');
        Route::get('{admission}', [AdmissionController::class, 'show'])->whereNumber('admission')->name('show');
    });
    Route::middleware('module:inpatient')->group(function () {
        // Maternity is enabled per hospital and shares the inpatient admission workflow.
        Route::middleware(['role:admin,doctor,nurse', 'module:inpatient', 'module:maternity'])->prefix('maternity')->name('maternity.')->group(function () {
            Route::get('episodes', [MaternityController::class, 'index'])->name('episodes.index');
            Route::post('admissions/{admission}/episodes', [MaternityController::class, 'start'])->whereNumber('admission')->name('episodes.start');
            Route::get('episodes/{maternityEpisode}', [MaternityController::class, 'show'])->whereNumber('maternityEpisode')->name('episodes.show');
            Route::post('episodes/{maternityEpisode}/delivery', [MaternityController::class, 'deliver'])->whereNumber('maternityEpisode')->name('episodes.delivery');
            Route::put('episodes/{maternityEpisode}/postpartum', [MaternityController::class, 'postpartum'])->whereNumber('maternityEpisode')->name('episodes.postpartum');
        });
        Route::post('admissions/{admission}/lab-results/{labRequest}/review', [AdmissionController::class, 'reviewLabResult'])
            ->middleware('role:admin,doctor')->whereNumber('admission')->whereNumber('labRequest')->name('admissions.lab-results.review');
        Route::post('admissions/{admission}/discharge', [AdmissionController::class, 'discharge'])
            ->middleware('role:admin,doctor')->whereNumber('admission')->name('admissions.discharge');
        Route::post('admissions/{admission}/declare-deceased', [AdmissionController::class, 'declareDeceased'])
            ->middleware('role:admin,doctor')->whereNumber('admission')->name('admissions.declare-deceased');
        Route::post('admissions/{admission}/death-certificate', [AdmissionController::class, 'issueDeathCertificate'])
            ->middleware('role:doctor')->whereNumber('admission')->name('admissions.death-certificate.issue');
        Route::get('admissions/{admission}/death-certificate', [AdmissionController::class, 'downloadDeathCertificate'])
            ->middleware('role:admin,doctor')->whereNumber('admission')->name('admissions.death-certificate.download');
        Route::post('admissions/{admission}/notes', [AdmissionController::class, 'addProgressNote'])
            ->middleware('role:doctor,nurse')->whereNumber('admission')->name('admissions.notes.store');
        Route::post('admissions/{admission}/vitals', [AdmissionController::class, 'recordVitals'])
            ->middleware('role:admin,nurse')->whereNumber('admission')->name('admissions.vitals.store');
        Route::post('admissions/{admission}/prescriptions', [AdmissionController::class, 'prescribe'])
            ->middleware('role:doctor')->whereNumber('admission')->name('admissions.prescriptions.store');
        Route::post('admissions/{admission}/sugar-checks', [AdmissionController::class, 'sugarCheck'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:sugar_checks'])->whereNumber('admission')->name('admissions.sugar-checks.store');
        Route::post('admissions/{admission}/fluid-entries', [AdmissionController::class, 'fluidEntry'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:fluid_balance'])->whereNumber('admission')->name('admissions.fluid-entries.store');
        Route::post('admissions/{admission}/oxygen', [AdmissionController::class, 'oxygen'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:oxygen'])->whereNumber('admission')->name('admissions.oxygen.store');
        Route::post('admissions/{admission}/nebulizer-uses', [AdmissionController::class, 'nebulizer'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:nebulizer'])->whereNumber('admission')->name('admissions.nebulizer.store');
        Route::post('admissions/{admission}/insulin-machine-blocks', [AdmissionController::class, 'startInsulinMachineBlock'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:insulin_machine'])->whereNumber('admission')->name('admissions.insulin-machine-blocks.store');
        Route::post('admissions/{admission}/insulin-machine-blocks/uses', [AdmissionController::class, 'recordInsulinMachineUse'])
            ->middleware(['role:admin,nurse,doctor', 'workflow.section:insulin_machine'])->whereNumber('admission')->name('admissions.insulin-machine-blocks.uses.store');
        Route::post('admissions/{admission}/dama', [AdmissionController::class, 'dama'])
            ->middleware('role:admin,doctor')->whereNumber('admission')->name('admissions.dama.store');
        Route::get('admissions/{admission}/dama/print', [AdmissionController::class, 'printDama'])
            ->whereNumber('admission')->name('admissions.dama.print');
        Route::get('admissions/{admission}/dama/witnesses/{witness}', [AdmissionController::class, 'damaWitness'])
            ->whereNumber('admission')->whereNumber('witness')->name('admissions.dama.witness');
    });

    // Department staff duty roster
    Route::get('nursing/roster', [NurseRosterController::class, 'index'])
        ->middleware(['role:admin,receptionist,nurse,chief_nurse,doctor,lab,pharmacist,chief_pharmacist,accountant,chief_accountant,mortuary_attendant', 'module:staff_roster'])->name('nursing.roster.index');
    Route::put('nursing/roster/{staff}', [NurseRosterController::class, 'update'])
        ->middleware(['role:admin,receptionist,nurse,chief_nurse,doctor,lab,pharmacist,chief_pharmacist,accountant,chief_accountant,mortuary_attendant', 'module:staff_roster'])->whereNumber('staff')->name('nursing.roster.update');

    Route::middleware(['role:admin,nurse'])->prefix('triage')->name('triage.')->group(function () {
        Route::get('/', [TriageController::class, 'index'])->name('index');
        Route::get('{visit}', [TriageController::class, 'show'])->name('show');
        Route::post('{visit}', [TriageController::class, 'store'])->name('store');
    });

    Route::middleware(['role:admin,nurse', 'module:medication_administration'])->prefix('nursing/medication-administrations')->name('nursing.administrations.')->group(function () {
        Route::get('/', [NursingAdministrationController::class, 'index'])->name('index');
        Route::get('visits/{visit}', [NursingAdministrationController::class, 'show'])->whereNumber('visit')->name('show');
        Route::post('visits/{visit}/prescriptions/{prescription}', [NursingAdministrationController::class, 'store'])
            ->whereNumber('visit')->whereNumber('prescription')->name('store');
        Route::post('visits/{visit}/discharge', [NursingAdministrationController::class, 'discharge'])->whereNumber('visit')->name('discharge');
    });
    Route::middleware(['role:admin,doctor', 'module:medication_administration'])->post('nursing/medication-administrations/visits/{visit}/prescriptions/{prescription}/waiver', [NursingAdministrationController::class, 'waive'])
        ->whereNumber('visit')->whereNumber('prescription')->name('nursing.administrations.waive');

    // Doctor: consultation workspace
    Route::middleware('role:doctor')->prefix('consultations')->name('consultations.')->scopeBindings()->group(function () {
        Route::get('/', [ConsultationController::class, 'index'])->name('index');
        Route::get('history', [ConsultationController::class, 'historyIndex'])->name('history.index');
        Route::get('surgeries', [OphthalmologyController::class, 'surgeryIndex'])->name('surgeries.index');
        Route::get('{visit}', [ConsultationController::class, 'show'])->name('show');
        Route::post('{visit}/start', [ConsultationController::class, 'start'])->name('start');
        Route::put('{visit}', [ConsultationController::class, 'update'])->name('update');
        Route::put('{visit}/complete', [ConsultationController::class, 'complete'])->name('complete');
        Route::post('{visit}/admit', [ConsultationController::class, 'admit'])->name('admit');

        Route::post('{visit}/prescriptions', [PrescriptionController::class, 'store'])->name('prescriptions.store');
        Route::post('{visit}/prescriptions/place-order', [PrescriptionController::class, 'placeOrder'])->name('prescriptions.place-order');
        Route::delete('{visit}/prescriptions/{prescription}', [PrescriptionController::class, 'destroy'])->name('prescriptions.destroy');
        Route::get('{visit}/prescriptions/{prescription}/print', [PrescriptionController::class, 'printExternal'])->name('prescriptions.print');

        Route::put('{visit}/eye-clinic', [OphthalmologyController::class, 'saveEyeClinicRecord'])->name('eye-clinic.update');
        Route::post('{visit}/surgeries', [OphthalmologyController::class, 'bookSurgery'])->name('surgeries.store');
        Route::patch('{visit}/surgeries/{surgeryBooking}', [OphthalmologyController::class, 'updateSurgeryPhase'])->name('surgeries.update');

        Route::post('{visit}/lab-requests', [LabRequestController::class, 'store'])->name('lab-requests.store');
        Route::delete('{visit}/lab-requests/{labRequest}', [LabRequestController::class, 'destroy'])->name('lab-requests.destroy');

        Route::post('{visit}/department-service-orders', [ConsultationOrderController::class, 'storeDepartmentService'])->name('department-service-orders.store');
        Route::delete('{visit}/department-service-orders/{consultationServiceOrder}', [ConsultationOrderController::class, 'destroyDepartmentService'])->name('department-service-orders.destroy');
        Route::post('{visit}/external-lab-requests', [ConsultationOrderController::class, 'storeExternalLabRequest'])->name('external-lab-requests.store');
        Route::get('{visit}/external-lab-requests/{externalLabRequest}/print', [ConsultationOrderController::class, 'printExternalLabRequest'])->name('external-lab-requests.print');
    });

    // ---------------- Laboratory ----------------
    // Order matters: the specific lab/... routes must come BEFORE lab/{labRequest}

    // Test catalog (admin and lab only)
    Route::middleware(['role:admin,lab', 'module:laboratory'])->prefix('lab/tests')->name('lab.tests.')->group(function () {
        Route::get('/', [LabTestController::class, 'index'])->name('index');
        Route::get('create', [LabTestController::class, 'create'])->name('create');
        Route::post('/', [LabTestController::class, 'store'])->name('store');
        Route::get('{labTest}/edit', [LabTestController::class, 'edit'])->name('edit');
        Route::put('{labTest}', [LabTestController::class, 'update'])->name('update');
        Route::patch('{labTest}/toggle', [LabTestController::class, 'toggle'])->name('toggle');
    });

    Route::middleware(['role:admin,lab', 'module:laboratory', 'module:lab_inventory'])->prefix('lab/inventory')->name('lab.inventory.')->group(function () {
        Route::get('/', [DepartmentInventoryController::class, 'index'])->name('index');
        Route::post('/', [DepartmentInventoryController::class, 'store'])->name('store');
        Route::post('{item}/restock', [DepartmentInventoryController::class, 'restock'])->name('restock');
        Route::post('{item}/consume', [DepartmentInventoryController::class, 'consume'])->name('consume');
    });

    // External lab requests (patients referred from other hospitals, or walk-in lab clients)
    Route::middleware(['role:admin,receptionist,lab', 'module:laboratory', 'module:external_lab'])->prefix('lab/referrals')->name('lab.referrals.')->group(function () {
        Route::get('create', [LabReferralController::class, 'create'])->name('create');
        Route::post('/', [LabReferralController::class, 'store'])->name('store');
        Route::delete('{visit}', [LabReferralController::class, 'destroy'])->name('destroy');
    });

    // Result attachments (private files, served through the controller)
    Route::get('lab/attachments/{attachment}', [LabAttachmentController::class, 'show'])
        ->middleware(['role:admin,lab,doctor,nurse', 'module:laboratory'])
        ->whereNumber('attachment')
        ->name('lab.attachments.show');

    Route::delete('lab/attachments/{attachment}', [LabAttachmentController::class, 'destroy'])
        ->middleware(['role:admin,lab', 'module:laboratory'])
        ->whereNumber('attachment')
        ->name('lab.attachments.destroy');

    // Lab requests and printable report: doctors get read-only access to results they requested
    Route::middleware(['role:admin,lab,doctor', 'module:laboratory'])->prefix('lab')->name('lab.')->group(function () {
        Route::get('/', [LabController::class, 'index'])->name('index');
        Route::get('visits/{visit}/report', [LabController::class, 'report'])->name('report');
        Route::get('{labRequest}', [LabController::class, 'show'])->whereNumber('labRequest')->name('show');
    });

    Route::put('lab/{labRequest}', [LabController::class, 'update'])
        ->middleware(['role:admin,lab', 'module:laboratory'])
        ->whereNumber('labRequest')
        ->name('lab.update');

    // Pharmacy
    Route::middleware(['role:admin,pharmacist,chief_pharmacist', 'main.pharmacy', 'module:pharmacy'])->prefix('pharmacy')->name('pharmacy.')->group(function () {
        Route::get('/', [PharmacyController::class, 'index'])->name('index');
        Route::get('audit', [PharmacyController::class, 'audit'])->middleware('role:admin,chief_pharmacist')->name('audit');
        Route::get('inventory', [PharmacyController::class, 'inventory'])->name('inventory');
        Route::post('inventory/{drug}/restock', [PharmacyController::class, 'restock'])->name('restock');
        Route::get('visits/{visit}', [PharmacyController::class, 'show'])->name('show');
        Route::post('visits/{visit}/dispense', [PharmacyController::class, 'dispense'])->name('dispense');

        Route::get('drugs/create', [DrugController::class, 'create'])->name('drugs.create');
        Route::post('drugs', [DrugController::class, 'store'])->name('drugs.store');
        Route::get('drugs/{drug}/edit', [DrugController::class, 'edit'])->name('drugs.edit');
        Route::put('drugs/{drug}', [DrugController::class, 'update'])->name('drugs.update');
        Route::patch('drugs/{drug}/toggle', [DrugController::class, 'toggle'])->name('drugs.toggle');
    });

    Route::middleware(['role:admin,pharmacist,chief_pharmacist,cashier', 'module:pharmacy', 'standalone.pharmacy'])
        ->prefix('standalone-pharmacy')->name('standalone-pharmacy.')->group(function () {
            Route::get('sales', [StandalonePharmacySaleController::class, 'index'])->name('sales.index');
            Route::get('sales/create', [StandalonePharmacySaleController::class, 'create'])->name('sales.create');
            Route::post('sales', [StandalonePharmacySaleController::class, 'store'])->name('sales.store');
            Route::get('sales/{sale}', [StandalonePharmacySaleController::class, 'show'])->whereNumber('sale')->name('sales.show');
        });

    // Finance reporting for administrators and accounting leadership.
    Route::middleware(['role:admin,chief_accountant', 'module:finance_reports'])->prefix('finance')->name('finance.')->group(function () {
        Route::get('/', [FinanceController::class, 'index'])->name('index');
        Route::get('export/pdf', [FinanceController::class, 'exportPdf'])->name('export.pdf');
    });

    Route::middleware(['role:admin,chief_accountant', 'module:finance_reports'])->prefix('reports')->name('reports.')->group(function () {
        Route::get('general', [GeneralReportController::class, 'index'])->name('general');
        Route::get('general/export/pdf', [GeneralReportController::class, 'exportPdf'])->name('general.export.pdf');
    });

    // Payment collection and invoice handling.
    Route::middleware('role:admin,accountant,receptionist')->prefix('billing')->name('billing.')->group(function () {
        Route::get('/', [BillingController::class, 'index'])->name('index');
        Route::get('invoices/{invoice}', [BillingController::class, 'show'])->name('show');
        Route::post('invoices/{invoice}/payments', [BillingController::class, 'pay'])->name('pay');
        Route::get('payments/{payment}/receipt', [BillingController::class, 'receipt'])->name('receipt');
    });
});

require __DIR__.'/auth.php';
