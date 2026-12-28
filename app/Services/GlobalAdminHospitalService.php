<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalSetting;
use App\Models\HospitalWorkflow;
use App\Models\Patient;
use App\Models\User;
use App\Support\HospitalContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Coordinates platform-level hospital onboarding and configuration.
 */
class GlobalAdminHospitalService
{
    public const MODULES = [
        'pharmacy' => 'Pharmacy',
        'mortuary' => 'Mortuary',
        'emergency' => 'A&E',
        'inpatient' => 'Inpatient admissions',
        'laboratory' => 'Laboratory',
        'external_lab' => 'External lab referrals',
        'staff_roster' => 'Staff duty roster',
        'appointments' => 'Appointments',
        'patient_id_card' => 'Patient ID cards',
        'patient_portal' => 'Patient Portal',
        'central_vitals' => 'Central Vitals',
        'medication_administration' => 'Medication Administration',
        'emergency_pharmacy' => 'A&E Pharmacy',
        'maternity' => 'Maternity',
        'lab_inventory' => 'Laboratory Inventory',
        'online_payments' => 'Online Payments',
        'finance_reports' => 'Finance Reports',
    ];

    private const MODULE_DEPENDENCIES = [
        'external_lab' => ['laboratory'],
        'lab_inventory' => ['laboratory'],
        'emergency_pharmacy' => ['emergency', 'pharmacy'],
        'maternity' => ['inpatient'],
        'online_payments' => ['patient_portal'],
    ];

    public function __construct(private readonly HospitalContext $context) {}

    /**
     * Return tenant-wide totals for the platform dashboard.
     *
     * @return array{hospital_count: int, active_hospital_count: int, staff_count: int, patient_count: int}
     */
    public function dashboard(): array
    {
        $hospitals = Hospital::query()->get(['id', 'is_active']);
        $hospitalIds = $hospitals->modelKeys();

        return [
            'hospital_count' => $hospitals->count(),
            'active_hospital_count' => $hospitals->where('is_active', true)->count(),
            'staff_count' => User::withoutGlobalScope('hospital')->whereIn('hospital_id', $hospitalIds)
                ->where('role', '!=', 'patient')
                ->where('is_global_admin', false)
                ->count(),
            'patient_count' => Patient::withoutGlobalScope('hospital')->whereIn('hospital_id', $hospitalIds)->count(),
        ];
    }

    /**
     * List hospitals with enabled modules, staff totals, patient totals, and active admin emails.
     *
     * @return Collection<int, Hospital>
     */
    public function hospitals(?Authenticatable $viewer = null): Collection
    {
        $hospitals = Hospital::query()
            ->select('hospitals.*')
            ->addSelect([
                'staff_count' => User::withoutGlobalScope('hospital')->selectRaw('count(*)')
                    ->whereColumn('users.hospital_id', 'hospitals.id')
                    ->where('users.role', '!=', 'patient')
                    ->where('users.is_global_admin', false),
                'patient_count' => Patient::withoutGlobalScope('hospital')->selectRaw('count(*)')
                    ->whereColumn('patients.hospital_id', 'hospitals.id'),
            ])
            ->orderBy('name')
            ->get();

        $hospitalIds = $hospitals->modelKeys();
        $enabledModules = HospitalModule::withoutGlobalScope('hospital')
            ->whereIn('hospital_id', $hospitalIds)
            ->where('enabled', true)
            ->orderBy('id')
            ->get()
            ->groupBy('hospital_id')
            ->map(fn ($modules) => $modules->pluck('module')->values()->all());
        $adminEmails = $viewer instanceof User && $viewer->isPlatformSuperAdmin()
            ? User::withoutGlobalScope('hospital')
                ->whereIn('hospital_id', $hospitalIds)
                ->where('role', 'admin')
                ->where('is_global_admin', false)
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['hospital_id', 'email'])
                ->groupBy('hospital_id')
                ->map(fn ($admins) => $admins->pluck('email')->unique()->values()->all())
            : collect();
        $workflows = HospitalWorkflow::withoutGlobalScope('hospital')
            ->whereIn('hospital_id', $hospitalIds)
            ->where('workflow', 'admission')
            ->where('is_active', true)
            ->orderByDesc('version')
            ->get()
            ->unique('hospital_id')
            ->keyBy('hospital_id');

        return $hospitals->each(function (Hospital $hospital) use ($enabledModules, $adminEmails, $workflows): void {
            $hospital->setAttribute('enabled_modules', $enabledModules->get($hospital->id, []));
            $hospital->setAttribute('admin_emails', $adminEmails->get($hospital->id, []));
            $hospital->setAttribute(
                'admission_template',
                data_get($workflows->get($hospital->id)?->definition, 'template', 'basic'),
            );
        });
    }

    /**
     * Return the requested hospital with the same summary fields as the list endpoint.
     */
    public function findHospital(Hospital $hospital, ?Authenticatable $viewer = null): Hospital
    {
        return $this->hospitals($viewer)->firstWhere('id', $hospital->id)
            ?? abort(404);
    }

    /**
     * Provision a hospital, its initial administrator when requested by a super-admin,
     * settings, modules, and admission workflow.
     *
     * The administrator receives a random temporary password and must use the
     * password-reset link returned by the API to set their own credential.
     *
     * @param  array{name: string, facility_type: string, slug?: string|null, admin_name?: string, admin_email?: string, modules?: array<int, string>, admission_template: string}  $data
     * @return array{hospital: Hospital, admin_email: string|null}
     */
    public function createHospital(array $data, ?Authenticatable $viewer = null): array
    {
        $this->validateModuleDependencies($data['modules'] ?? []);
        $createInitialAdmin = $viewer instanceof User && $viewer->isPlatformSuperAdmin();

        $previousHospitalId = $this->context->id();

        try {
            $hospital = DB::transaction(function () use ($data, $createInitialAdmin): Hospital {
                $slug = ($data['slug'] ?? null) ?: Str::slug($data['name']);
                $slug = $slug ?: 'hospital';
                $baseSlug = $slug;
                $suffix = 2;

                while (Hospital::query()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix++;
                }

                $hospital = Hospital::create([
                    'name' => $data['name'],
                    'slug' => $slug,
                    'facility_type' => $data['facility_type'] ?? 'hospital',
                    'is_active' => true,
                ]);
                $this->context->set((int) $hospital->id);

                $enabledModules = ($data['facility_type'] ?? 'hospital') === 'standalone_pharmacy'
                    ? ['pharmacy', 'finance_reports', 'staff_roster']
                    : ($data['modules'] ?? []);

                if ($createInitialAdmin) {
                    $this->createHospitalAdministrator($hospital, $data);
                }

                HospitalSetting::create([
                    'hospital_id' => $hospital->id,
                    'name' => $hospital->name,
                    'prescription_fulfillment_mode' => in_array('pharmacy', $enabledModules, true) ? 'in_house' : 'external',
                ]);

                foreach (self::MODULES as $key => $label) {
                    $hospital->modules()->create([
                        'module' => $key,
                        'enabled' => in_array($key, $enabledModules, true),
                    ]);
                }

                if (! $hospital->isStandalonePharmacy()) {
                    HospitalWorkflow::create([
                        'hospital_id' => $hospital->id,
                        'workflow' => 'admission',
                        'version' => 1,
                        'definition' => $this->admissionWorkflow($data['admission_template']),
                        'is_active' => true,
                        'published_at' => now(),
                    ]);
                }

                if ($hospital->isStandalonePharmacy()) {
                    Department::create([
                        'name' => Department::PHARMACY_NAME,
                        'has_ward' => false,
                    ]);
                }

                return $hospital;
            });
        } finally {
            $this->context->set($previousHospitalId);
        }

        return [
            'hospital' => $this->findHospital($hospital, $viewer),
            'admin_email' => $createInitialAdmin ? $data['admin_email'] : null,
        ];
    }

    /**
     * Create an administrator for a hospital after onboarding.
     *
     * @param  array{name: string, email: string}  $data
     */
    public function createHospitalAdmin(
        Hospital $hospital,
        array $data,
        ?Authenticatable $viewer = null,
    ): User {
        abort_unless($viewer instanceof User && $viewer->isPlatformSuperAdmin(), 403);

        $previousHospitalId = $this->context->id();

        try {
            $this->context->set((int) $hospital->id);

            return $this->createHospitalAdministrator($hospital, [
                'admin_name' => $data['name'],
                'admin_email' => $data['email'],
            ]);
        } finally {
            $this->context->set($previousHospitalId);
        }
    }

    /**
     * Create a hospital administrator with a random password.
     *
     * @param  array{admin_name: string, admin_email: string}  $data
     */
    private function createHospitalAdministrator(Hospital $hospital, array $data): User
    {
        $admin = new User;
        $admin->name = $data['admin_name'];
        $admin->email = $data['admin_email'];
        $admin->role = 'admin';
        $admin->password = Str::random(48);
        $admin->hospital_id = $hospital->id;
        $admin->is_active = true;
        $admin->save();

        return $admin;
    }

    /**
     * Replace enabled modules and publish a new admission workflow version.
     *
     * @param  array{modules?: array<int, string>, admission_template: string}  $data
     */
    public function updateConfiguration(
        Hospital $hospital,
        array $data,
        ?Authenticatable $viewer = null,
    ): Hospital {
        if ($hospital->isStandalonePharmacy()) {
            $data['modules'] = array_values(array_unique([
                'pharmacy',
                ...array_intersect($data['modules'] ?? [], ['staff_roster', 'finance_reports']),
            ]));
        }

        $this->validateModuleDependencies($data['modules'] ?? []);
        $previousHospitalId = $this->context->id();

        try {
            $this->context->set((int) $hospital->id);

            DB::transaction(function () use ($data, $hospital): void {
                $enabledModules = $data['modules'] ?? [];
                foreach (self::MODULES as $key => $label) {
                    $module = HospitalModule::query()->firstOrNew(['module' => $key]);
                    $module->enabled = in_array($key, $enabledModules, true);
                    $module->save();
                }

                if (! in_array('pharmacy', $enabledModules, true)) {
                    HospitalSetting::current()->update(['prescription_fulfillment_mode' => 'external']);
                }

                if (! $hospital->isStandalonePharmacy()) {
                    $version = (int) HospitalWorkflow::query()
                        ->where('workflow', 'admission')
                        ->max('version') + 1;
                    HospitalWorkflow::query()
                        ->where('workflow', 'admission')
                        ->where('is_active', true)
                        ->update(['is_active' => false]);
                    HospitalWorkflow::create([
                        'workflow' => 'admission',
                        'version' => $version,
                        'definition' => $this->admissionWorkflow($data['admission_template']),
                        'is_active' => true,
                        'published_at' => now(),
                    ]);
                }
            });
        } finally {
            $this->context->set($previousHospitalId);
        }

        return $this->findHospital($hospital, $viewer);
    }

    /** Set the hospital's active state to an explicit value so repeated requests are idempotent. */
    public function setHospitalActive(
        Hospital $hospital,
        bool $isActive,
        ?Authenticatable $viewer = null,
    ): Hospital {
        $hospital->update(['is_active' => $isActive]);

        return $this->findHospital($hospital, $viewer);
    }

    /**
     * Return the platform's module catalog with dependency metadata for client forms.
     *
     * @return array<int, array{key: string, label: string, requires: array<int, string>}>
     */
    public function moduleCatalog(): array
    {
        return collect(self::MODULES)
            ->map(fn (string $label, string $key) => [
                'key' => $key,
                'label' => $label,
                'requires' => self::MODULE_DEPENDENCIES[$key] ?? [],
            ])
            ->values()
            ->all();
    }

    /**
     * Ensure selected modules include every prerequisite required by dependent modules.
     *
     * @param  array<int, string>  $enabled
     */
    public function validateModuleDependencies(array $enabled): void
    {
        foreach (self::MODULE_DEPENDENCIES as $module => $requiredModules) {
            if (! in_array($module, $enabled, true)) {
                continue;
            }

            foreach ($requiredModules as $requiredModule) {
                if (! in_array($requiredModule, $enabled, true)) {
                    throw ValidationException::withMessages([
                        'modules' => self::MODULES[$module].' requires '.self::MODULES[$requiredModule].'.',
                    ]);
                }
            }
        }
    }

    /**
     * Build the standard admission workflow definition used for new versions.
     *
     * @return array{template: string, sections: array<int, array{key: string, enabled: bool, required: bool}>, custom_fields: array}
     */
    private function admissionWorkflow(string $template): array
    {
        $sections = [
            ['key' => 'admission_details', 'enabled' => true, 'required' => true],
            ['key' => 'vitals', 'enabled' => true, 'required' => true],
            ['key' => 'care_notes', 'enabled' => true, 'required' => false],
        ];

        foreach (['sugar_checks', 'fluid_balance', 'oxygen', 'nebulizer', 'insulin_machine'] as $section) {
            $sections[] = [
                'key' => $section,
                'enabled' => $template === 'current',
                'required' => false,
            ];
        }

        return [
            'template' => $template,
            'sections' => $sections,
            'custom_fields' => [],
        ];
    }
}
