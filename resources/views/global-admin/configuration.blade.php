@extends('layouts.global-admin', ['title' => 'Workspace configuration'])

@section('content')
@php
    $activeWorkspaces = $hospitals->where('is_active', true)->count();
    $standalonePharmacies = $hospitals->filter->isStandalonePharmacy()->count();
    $enabledModuleAssignments = $hospitals->sum(fn ($hospital) => count($hospital->enabled_modules));
@endphp

<div class="space-y-7">
    <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
        <div>
            <p class="text-xs font-bold uppercase tracking-[.16em] text-[#c81020]">Platform setup</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight">Workspace configuration</h1>
            <p class="mt-1 max-w-3xl text-sm text-slate-600">Review the configuration currently applied to every hospital and standalone pharmacy, then open a workspace to make controlled changes.</p>
        </div>
        <a href="{{ route('global-admin.hospitals.create') }}" class="inline-flex items-center justify-center rounded-md bg-[#e51d2a] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#c81020]">+ Add workspace</a>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Total workspaces</p><p class="mt-2 text-3xl font-bold text-slate-950">{{ number_format($hospitals->count()) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Active workspaces</p><p class="mt-2 text-3xl font-bold text-green-700">{{ number_format($activeWorkspaces) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Enabled module assignments</p><p class="mt-2 text-3xl font-bold text-[#c81020]">{{ number_format($enabledModuleAssignments) }}</p></article>
        <article class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm"><p class="text-xs font-bold uppercase tracking-wide text-slate-500">Standalone pharmacies</p><p class="mt-2 text-3xl font-bold text-slate-950">{{ number_format($standalonePharmacies) }}</p></article>
    </div>

    <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="border-b border-slate-200 px-5 py-4 sm:px-6">
            <h2 class="text-lg font-bold">Current workspace configurations</h2>
            <p class="mt-1 text-sm text-slate-600">This is the saved configuration currently controlling each workspace.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-[1050px] text-left text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr><th class="px-5 py-3">Workspace</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Enabled modules</th><th class="px-5 py-3">Admission workflow</th><th class="px-5 py-3">Last updated</th><th class="px-5 py-3"></th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($hospitals as $hospital)
                        <tr class="align-top hover:bg-slate-50/70">
                            <td class="px-5 py-4">
                                <p class="font-bold text-slate-950">{{ $hospital->name }}</p>
                                <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-slate-500">
                                    <span>{{ $hospital->slug }}</span>
                                    <span class="rounded-full bg-teal-50 px-2 py-0.5 font-semibold text-teal-800">{{ $hospital->isStandalonePharmacy() ? 'Standalone pharmacy' : 'Hospital' }}</span>
                                </div>
                            </td>
                            <td class="px-5 py-4">
                                <span class="inline-flex items-center gap-2 text-xs font-bold {{ $hospital->is_active ? 'text-green-700' : 'text-slate-500' }}"><span class="h-2 w-2 rounded-full {{ $hospital->is_active ? 'bg-green-500' : 'bg-slate-400' }}"></span>{{ $hospital->is_active ? 'Active' : 'Inactive' }}</span>
                            </td>
                            <td class="px-5 py-4">
                                <p class="mb-2 text-xs font-semibold text-slate-500">{{ count($hospital->enabled_modules) }} enabled</p>
                                <div class="flex max-w-xl flex-wrap gap-1.5">
                                    @forelse ($hospital->enabled_modules as $module)
                                        <span class="rounded-full border border-red-100 bg-red-50 px-2.5 py-1 text-xs font-semibold text-[#a70e1a]">{{ $modules[$module] ?? str($module)->headline() }}</span>
                                    @empty
                                        <span class="text-xs text-slate-400">No modules enabled</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-5 py-4">
                                @if ($hospital->isStandalonePharmacy())
                                    <span class="text-xs text-slate-400">Not applicable</span>
                                @else
                                    <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-bold text-slate-700">{{ str($hospital->admission_template)->headline() }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-xs text-slate-500">{{ $hospital->updated_at?->format('d M Y, g:i A') ?? '—' }}</td>
                            <td class="px-5 py-4 text-right"><a href="{{ route('global-admin.hospitals.edit', $hospital) }}" class="inline-flex rounded-md border border-[#e51d2a] px-3 py-2 text-xs font-bold text-[#c81020] hover:bg-red-50">Configure workspace</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-12 text-center text-slate-500">No workspaces exist yet. Add a workspace to begin configuring the platform.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
            <div><h2 class="text-lg font-bold">Available platform modules</h2><p class="mt-1 text-sm text-slate-600">The feature catalog available when configuring hospital workspaces.</p></div>
            <span class="w-fit rounded-full bg-slate-100 px-3 py-1.5 text-xs font-bold text-slate-600">{{ count($modules) }} modules</span>
        </div>
        <div class="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($modules as $key => $label)
                <article class="rounded-lg border border-slate-200 p-4">
                    <div class="flex items-center justify-between gap-3"><h3 class="font-bold">{{ $label }}</h3><span class="rounded-full bg-green-50 px-2.5 py-1 text-xs font-bold text-green-700">Available</span></div>
                    <p class="mt-2 text-xs leading-5 text-slate-600">{{ match ($key) { 'pharmacy' => 'Medication dispensing and pharmacy operations.', 'mortuary' => 'Mortuary case and body management.', 'emergency' => 'Accident and emergency department workflows.', 'inpatient' => 'Admission and inpatient care workflows.', 'maternity' => 'Labor, delivery, postpartum, and newborn records; requires Inpatient.', 'laboratory' => 'In-house laboratory requests, processing, and results.', 'external_lab' => 'External referrals and walk-in lab clients; requires Laboratory.', 'staff_roster' => 'Staff duty assignment and weekly roster management.', 'appointments' => 'Staff and patient appointment booking and management.', 'patient_id_card' => 'Print patient identification cards after registration.', 'patient_portal' => 'Patient access to visits, reports, invoices, and portal tools.', 'central_vitals' => 'Central OPD vitals coverage across departments.', 'medication_administration' => 'Nursing medication administration records and workflows.', 'emergency_pharmacy' => 'Emergency medication inventory; requires A&E and Pharmacy.', 'lab_inventory' => 'Laboratory supply inventory; requires Laboratory.', 'online_payments' => 'Online invoice payments; requires Patient Portal.', 'finance_reports' => 'Finance overview and downloadable reports.', default => 'Hospital feature.' } }}</p>
                </article>
            @endforeach
        </div>
    </section>
</div>
@endsection
