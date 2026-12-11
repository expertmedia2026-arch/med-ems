<x-app-layout>
    <x-slot name="header">Nursing care · {{ $visit->patient->full_name }}</x-slot>

    @php
        $patient = $visit->patient;
        $incomplete = $visit->prescriptions->filter(fn ($rx) => ! $rx->administration_waived_at && ($rx->status->value !== 'completed' || $rx->administered_count < $rx->required_administration_count));
    @endphp

    <div class="mb-6 flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-white p-5 shadow-sm">
        <div>
            <p class="font-medium">{{ $visit->patient->full_name }} <span class="font-mono text-sm text-slate-500">{{ $visit->patient->hospital_number }}</span></p>
            <p class="mt-1 text-sm text-slate-500">Department: {{ $visit->department?->name ?? '—' }} · Doctor: {{ $visit->doctor?->name ?? '—' }} · {{ $visit->status->value === 'in_consultation' ? 'Consultation in progress' : ($visit->is_emergency ? 'A&E care started' : 'Consultation completed') }} {{ ($visit->closed_at ?? $visit->checked_in_at)?->format('d M Y, g:i A') }}</p>
        </div>
        <a href="{{ route('nursing.administrations.index') }}" class="text-sm text-teal-700 hover:underline">← Nursing queue</a>
    </div>

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            <ul class="list-inside list-disc">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <section class="mb-6 overflow-hidden rounded-xl border border-blue-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-blue-100 bg-blue-50 px-5 py-3">
            <div>
                <h2 class="font-semibold text-blue-950">Consultation details</h2>
                <p class="mt-0.5 text-xs text-blue-800">For nursing reference · view only</p>
            </div>
            <span class="text-xs text-slate-600">{{ $visit->status->value === 'in_consultation' ? 'Doctor’s work in progress' : ($visit->is_emergency ? 'A&E care in progress' : 'Seen by '.($visit->doctor?->name ?? '—').' · '.$visit->closed_at?->format('d M Y, g:i A')) }}</span>
        </div>
        <div class="grid gap-5 p-5 lg:grid-cols-2">
            <dl class="space-y-3 text-sm">
                <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Presenting complaint</dt><dd class="mt-1 whitespace-pre-line text-slate-900">{{ $visit->complaint ?: '—' }}</dd></div>
                <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Diagnosis</dt><dd class="mt-1 whitespace-pre-line font-medium text-slate-900">{{ $visit->diagnosis ?: '—' }}</dd></div>
                <div><dt class="text-xs font-medium uppercase tracking-wide text-slate-500">Doctor’s clinical notes</dt><dd class="mt-1 whitespace-pre-line text-slate-700">{{ $visit->clinical_notes ?: 'No clinical notes recorded.' }}</dd></div>
                @if ($patient->allergies)
                    <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-900"><dt class="text-xs font-semibold uppercase tracking-wide">Patient allergies</dt><dd class="mt-1">{{ $patient->allergies }}</dd></div>
                @endif
            </dl>

            <div>
                <h3 class="text-xs font-medium uppercase tracking-wide text-slate-500">Vitals at consultation</h3>
                @if ($visit->vitals)
                    <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-3">
                        @foreach ([
                            'Temperature' => $visit->vitals->temperature ? $visit->vitals->temperature.' °C' : null,
                            'Pulse' => $visit->vitals->pulse ? $visit->vitals->pulse.' bpm' : null,
                            'Blood pressure' => $visit->vitals->blood_pressure,
                            'Respiratory rate' => $visit->vitals->respiratory_rate ? $visit->vitals->respiratory_rate.' /min' : null,
                            'Oxygen saturation' => $visit->vitals->spo2 ? $visit->vitals->spo2.'%' : null,
                            'Weight' => $visit->vitals->weight ? $visit->vitals->weight.' kg' : null,
                        ] as $label => $value)
                            <div class="rounded-lg bg-slate-50 px-3 py-2"><p class="text-[11px] text-slate-500">{{ $label }}</p><p class="mt-0.5 text-sm font-semibold text-slate-900">{{ $value ?: '—' }}</p></div>
                        @endforeach
                    </div>
                @else
                    <p class="mt-2 text-sm text-slate-500">No vitals recorded.</p>
                @endif

                @if ($visit->labRequests->isNotEmpty())
                    <div class="mt-4 border-t pt-3">
                        <h3 class="text-xs font-medium uppercase tracking-wide text-slate-500">Consultation tests</h3>
                        <ul class="mt-2 space-y-1 text-sm text-slate-700">
                            @foreach ($visit->labRequests as $request)
                                <li class="flex items-center justify-between gap-3"><span>{{ $request->test?->name ?? 'Lab test' }}</span><span class="text-xs text-slate-500">{{ $request->status->label() }}</span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </div>
    </section>

    <div class="mb-6">@include('emergency._progress-notes', ['visit' => $visit])</div>

    @forelse ($visit->prescriptions as $rx)
        @continue (($rx->fulfillment_mode ?? 'in_house') === 'external')
        @php
            $isInpatientInsulin = $visit->status->value === 'inpatient' && str_contains(strtolower($rx->display_name), 'insulin');
            $hasPaidMachineBottle = $isInpatientInsulin && $visit->admission?->insulinMachineUses?->contains(fn ($use) => (int) $use->prescription_id === (int) $rx->id && (bool) $use->block?->payment_complete);
        @endphp
        <section class="mb-5 rounded-xl border bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold">{{ $rx->display_name }}</h2>
                    <p class="mt-1 text-sm text-slate-600">{{ $rx->dosage }} · {{ $rx->frequency }} · {{ $rx->duration }}</p>
                    <p class="mt-1 text-xs text-slate-500">{{ $rx->administered_count }} of {{ $rx->required_administration_count }} administrations recorded</p>
                </div>
                @if ($rx->administration_waived_at)
                    <x-badge color="slate">Waived by doctor/admin</x-badge>
                @elseif (! $rx->is_paid)
                    <x-badge color="amber">Waiting for payment</x-badge>
                @elseif ($rx->status->value === 'completed' && $rx->stockReservation?->status === 'fulfilled')
                    <x-badge color="green">Dispensed · ready for nursing</x-badge>
                @else
                    <x-badge color="amber">Waiting for pharmacy</x-badge>
                @endif
            </div>

            @if ($rx->administration_waived_at)
                <p class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">Waiver reason: {{ $rx->administration_waiver_reason }}</p>
            @endif

            @if (! $rx->administration_waived_at && ! $rx->is_paid && $rx->administered_count < $rx->required_administration_count)
                <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Administration is locked until this medicine is paid for.</p>
            @elseif (! $rx->administration_waived_at && ($rx->status->value !== 'completed' || $rx->stockReservation?->status !== 'fulfilled') && $rx->administered_count < $rx->required_administration_count)
                <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Administration is locked until pharmacy dispenses this medicine.</p>
            @endif

            @if ($rx->administrations->isNotEmpty())
                <div class="mt-4 border-t pt-3">
                    <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Administration history</h3>
                    <ul class="mt-2 space-y-2 text-sm">
                        @foreach ($rx->administrations as $record)
                            <li class="rounded-lg bg-slate-50 px-3 py-2">
                                <span class="font-medium">{{ ucfirst(str_replace('_', ' ', $record->status)) }}</span>
                                @if ($record->administered_at) · {{ $record->administered_at->format('d M Y, g:i A') }} @endif
                                @if ($record->nurse) · {{ $record->nurse->name }} @endif
                                @if ($record->dose) · Dose: {{ $record->dose }} @endif
                                @if ($record->route) · Route: {{ $record->route }} @endif
                                @if ($record->site) · Site: {{ $record->site }} @endif
                                @if ($record->reason)<span class="mt-1 block text-xs text-slate-600">Reason: {{ $record->reason }}</span>@endif
                                @if ($record->notes)<span class="mt-1 block text-xs text-slate-600">Notes: {{ $record->notes }}</span>@endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if (! $rx->administration_waived_at && $rx->status->value === 'completed' && $rx->stockReservation?->status === 'fulfilled' && $rx->administered_count < $rx->required_administration_count && (! $isInpatientInsulin || $hasPaidMachineBottle))
                <form method="POST" action="{{ route('nursing.administrations.store', [$visit, $rx]) }}" class="mt-4 grid gap-3 border-t pt-4 sm:grid-cols-2">
                    @csrf
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">Outcome</label>
                        <select name="status" required class="w-full rounded-lg border-slate-300 text-sm">
                            <option value="administered">Administered</option>
                            <option value="refused">Patient refused</option>
                            <option value="deferred">Deferred</option>
                            <option value="not_given">Not given</option>
                        </select>
                    </div>
                    <div><label class="mb-1 block text-xs font-medium text-slate-600">Dose given</label><input name="dose" value="{{ $rx->dosage }}" class="w-full rounded-lg border-slate-300 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-medium text-slate-600">Route</label><input name="route" placeholder="e.g. IM, IV, SC" class="w-full rounded-lg border-slate-300 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-medium text-slate-600">Site</label><input name="site" placeholder="e.g. left deltoid" class="w-full rounded-lg border-slate-300 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-medium text-slate-600">Reason if not given</label><input name="reason" maxlength="2000" class="w-full rounded-lg border-slate-300 text-sm"></div>
                    <div><label class="mb-1 block text-xs font-medium text-slate-600">Notes</label><input name="notes" maxlength="2000" class="w-full rounded-lg border-slate-300 text-sm"></div>
                    <div class="sm:col-span-2"><button @disabled(! $rx->is_paid) class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-medium text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-600 disabled:hover:bg-slate-300">Record outcome</button></div>
                </form>
            @elseif (! $rx->administration_waived_at && $isInpatientInsulin && ! $hasPaidMachineBottle && $rx->administered_count < $rx->required_administration_count)
                <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Open and record a bottle in a paid insulin machine block before charting this dose.</p>
                @if ($visit->admission)
                    <a href="{{ route('admissions.show', $visit->admission) }}#insulin-machine-chart" class="mt-2 inline-flex rounded-lg border border-teal-700 px-3 py-2 text-sm font-medium text-teal-700 hover:bg-teal-50">Open admission insulin machine chart</a>
                @endif
            @endif
        </section>
    @empty
        <p class="rounded-xl border bg-white p-8 text-center text-slate-500">No hospital-administered medicines are recorded for this visit.</p>
    @endforelse

    <section class="rounded-xl border bg-white p-5 shadow-sm">
        @if ($visit->is_emergency && $visit->status->value === 'in_consultation')
            <p class="text-sm text-rose-900">A&E care remains open. Continue recording observations and medication doses; the attending doctor records the A&E outcome when care is complete.</p>
            <a href="{{ route('triage.show', $visit) }}" class="mt-3 inline-flex rounded-lg border border-rose-700 px-4 py-2 text-sm font-medium text-rose-800 hover:bg-rose-50">Record A&E observations</a>
        @elseif ($visit->status->value === 'inpatient' && $visit->admission)
            <p class="text-sm text-teal-800">This patient is admitted to {{ $visit->admission->department?->name ?? 'the ward' }}. Nursing administrations are recorded here; the attending doctor completes the discharge from the admission record.</p>
            <a href="{{ route('admissions.show', $visit->admission) }}" class="mt-3 inline-flex rounded-lg border border-teal-700 px-4 py-2 text-sm font-medium text-teal-700 hover:bg-teal-50">Open inpatient record</a>
        @elseif ($visit->status->value === 'in_consultation')
            <p class="text-sm text-blue-800">The consultation is still in progress. You can review the doctor’s notes and vitals here; nursing administration becomes available after payment and pharmacy dispensing.</p>
        @elseif ($visit->discharged_at)
            <p class="text-sm text-green-800">Discharged {{ $visit->discharged_at->format('d M Y, g:i A') }} by {{ $visit->dischargeActor?->name ?? 'staff' }}.</p>
        @elseif ($incomplete->isEmpty())
            <p class="mb-3 text-sm text-slate-600">All required nursing administrations are complete or have a documented doctor/admin waiver.</p>
            <form method="POST" action="{{ route('nursing.administrations.discharge', $visit) }}">
                @csrf
                <button class="rounded-lg bg-green-700 px-4 py-2 text-sm font-medium text-white hover:bg-green-800">Complete nursing care and discharge</button>
            </form>
        @else
            <p class="text-sm text-amber-800">Discharge is blocked while required injections are awaiting pharmacy or nursing action. If an order will not be given, the attending doctor must review and waive it with a reason.</p>
        @endif
    </section>
</x-app-layout>
