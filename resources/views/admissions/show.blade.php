<x-app-layout>
    <x-slot name="header">Inpatient record</x-slot>

    @php
        $isActive = $admission->status->value === 'active';
        $visit = $admission->visit;
        $sugarCheckFee = (float) \App\Models\HospitalSetting::current()->sugar_check_fee;
        $insulinMachineFee = (float) \App\Models\HospitalSetting::current()->nebulizer_fee_per_three_uses;
        $insulinMachineBlock = $admission->insulinMachineBlocks->first();
        $insulinMachineUses = $insulinMachineBlock?->uses ?? collect();
        $insulinPrescriptions = $visit->prescriptions->filter(fn ($prescription) =>
            ($prescription->fulfillment_mode ?? 'in_house') === 'in_house'
            &&
            str_contains(strtolower($prescription->display_name), 'insulin')
            && $prescription->status->value === 'completed'
            && $prescription->is_paid
            && $prescription->stockReservation?->status === 'fulfilled'
        )->values();
        $hasInsulinPrescription = $visit->prescriptions->contains(fn ($prescription) => ($prescription->fulfillment_mode ?? 'in_house') === 'in_house' && str_contains(strtolower($prescription->display_name), 'insulin'));
        $fluidPrescriptions = $visit->prescriptions->filter(fn ($prescription) =>
            ($prescription->fulfillment_mode ?? 'in_house') === 'in_house'
            && $prescription->drug?->is_fluid
            && $prescription->status->value === 'completed'
            && $prescription->is_paid
            && $prescription->stockReservation?->status === 'fulfilled'
        )->values();
        $fluidDefaultFlow = $fluidPrescriptions->isEmpty() ? 'output' : old('flow', 'intake');
        $input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-teal-600 focus:ring-teal-600';
        $label = 'block text-sm font-medium text-slate-700';
        $enabledAdmissionSections = collect($admissionWorkflow['sections'] ?? [])
            ->filter(fn ($section) => ($section['enabled'] ?? false) === true)
            ->pluck('key')->all();
    @endphp

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('admissions.index') }}" class="text-sm font-medium text-teal-700 hover:underline">← Admissions</a>
        <div class="flex flex-wrap gap-2">
            @if (auth()->user()->hospital?->hasModule('medication_administration') && $visit->prescriptions->contains(fn ($prescription) => $prescription->requires_in_facility_administration))
                <a href="{{ route('nursing.administrations.show', $visit) }}" class="rounded-lg border border-teal-700 px-3 py-2 text-sm font-medium text-teal-700 hover:bg-teal-50">Open nursing care</a>
            @endif
            <a href="{{ route('patients.show', $admission->patient) }}" class="rounded-lg border px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Patient record</a>
        </div>
    </div>

    @if (session('success'))<div class="mb-5 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>@endif
    @if ($errors->any())
        <div class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"><p class="font-semibold">Please review the information below.</p><ul class="mt-1 list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif

    @if ($admission->surgeryBookings->isNotEmpty())
        <section class="mb-6 rounded-xl border border-violet-200 bg-white p-5 shadow-sm">
            <h2 class="font-semibold text-slate-900">Surgery and perioperative care</h2>
            <p class="mt-1 text-sm text-slate-600">This admission is linked to the patient’s surgery booking. Complete the pre-operative checks before starting and record the postoperative plan before discharge.</p>
            <div class="mt-4 space-y-4">
                @foreach ($admission->surgeryBookings as $booking)
                    <article class="rounded-lg border p-4">
                        <div class="flex flex-wrap justify-between gap-2"><div><p class="font-medium">{{ $booking->procedure_name }}{{ $booking->eye ? ' · '.ucfirst($booking->eye).' eye' : '' }}</p><p class="text-sm text-slate-500">{{ $booking->scheduled_at->format('d M Y, g:i A') }} · Surgeon {{ $booking->surgeon->name }}</p></div><x-badge :color="$booking->status === 'completed' ? 'green' : ($booking->status === 'cancelled' ? 'red' : 'amber')">{{ str_replace('_', ' ', ucfirst($booking->status)) }}</x-badge></div>
                        @if ($booking->preoperative_assessment)<p class="mt-3 text-sm"><strong>Pre-operative assessment:</strong> {{ $booking->preoperative_assessment }}</p>@endif
                        @if ($booking->operation_notes)<p class="mt-2 text-sm"><strong>Operation:</strong> {{ $booking->operation_notes }}</p>@endif
                        @if ($booking->postoperative_notes)<p class="mt-2 text-sm"><strong>Postoperative care:</strong> {{ $booking->postoperative_notes }}</p>@endif
                        @if ($booking->surgery_started_at)<p class="mt-2 text-sm"><strong>Started:</strong> {{ $booking->surgery_started_at->format('d M Y, g:i A') }}{{ $booking->surgeryStarter?->name ? ' by '.$booking->surgeryStarter->name : '' }}</p>@endif
                        @if ($booking->cancellation_reason)<p class="mt-2 text-sm text-red-700"><strong>Cancellation reason:</strong> {{ $booking->cancellation_reason }}</p>@endif
                        @if ($booking->follow_up_date)<p class="mt-2 text-sm"><strong>Follow-up:</strong> {{ $booking->follow_up_date->format('d M Y') }}</p>@endif
                        @if ($isActive && auth()->id() === $booking->surgeon_id)
                            <form method="POST" action="{{ route('consultations.surgeries.update', [$visit, $booking]) }}" class="mt-4 grid gap-3 border-t pt-4 sm:grid-cols-2">
                                @csrf @method('PATCH')
                                @if ($booking->status === 'booked')
                                    <input type="hidden" name="phase" value="preoperative"><label class="{{ $label }} sm:col-span-2">Pre-operative assessment<textarea name="preoperative_assessment" required rows="2" class="{{ $input }}"></textarea></label><div class="sm:col-span-2 flex justify-end"><button class="rounded-lg border px-3 py-2 text-sm">Complete pre-op assessment</button></div>
                                @elseif ($booking->status === 'preoperative_ready')
                                    <input type="hidden" name="phase" value="start"><p class="self-center text-sm">Pre-op is complete. Start the procedure when ready.</p><div class="flex justify-end"><button class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Start surgery</button></div>
                                @elseif ($booking->status === 'in_progress')
                                    <input type="hidden" name="phase" value="complete"><label class="{{ $label }}">Operation notes<textarea name="operation_notes" required rows="2" class="{{ $input }}"></textarea></label><label class="{{ $label }}">Post-operative care<textarea name="postoperative_notes" required rows="2" class="{{ $input }}"></textarea></label><label class="{{ $label }}">Follow-up date<input type="date" name="follow_up_date" class="{{ $input }}"></label><div class="flex items-end justify-end"><button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Complete surgery and record post-op</button></div>
                                @endif
                            </form>
                            @if (in_array($booking->status, ['booked', 'preoperative_ready'], true))
                                <form method="POST" action="{{ route('consultations.surgeries.update', [$visit, $booking]) }}" class="mt-3 flex flex-wrap gap-2">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="phase" value="cancel">
                                    <input name="cancellation_reason" required maxlength="1000" placeholder="Reason to cancel" class="rounded-lg border-slate-300 text-sm">
                                    <button class="text-sm font-medium text-red-700 hover:underline">Cancel surgery booking</button>
                                </form>
                            @endif
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    {{-- The admission is the entry point for labor and links to the shared maternity episode afterward. --}}
    @if (auth()->user()->hospital?->hasModule('maternity'))
        <section class="mb-6 rounded-xl border border-pink-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold text-slate-900">Maternity care</h2>
                    <p class="mt-1 text-sm text-slate-600">Record labor, delivery and postpartum information for this admission.</p>
                </div>
                @if ($admission->maternityEpisode)
                    <a href="{{ route('maternity.episodes.show', $admission->maternityEpisode) }}" class="rounded-lg border border-pink-700 px-3 py-2 text-sm font-semibold text-pink-800 hover:bg-pink-50">Open maternity episode</a>
                @elseif ($isActive)
                    <form method="POST" action="{{ route('maternity.episodes.start', $admission) }}" class="w-full space-y-3 md:max-w-2xl">
                        @csrf
                        <label for="labor_started_at" class="{{ $label }}">Labor began</label>
                        <input id="labor_started_at" type="datetime-local" name="labor_started_at" value="{{ old('labor_started_at', now()->format('Y-m-d\TH:i')) }}" class="{{ $input }}">
                        @error('labor_started_at')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        <fieldset>
                            <legend class="{{ $label }}">Did the patient bring delivery materials?</legend>
                            <div class="mt-2 flex flex-wrap gap-4 text-sm text-slate-700">
                                <label class="inline-flex items-center gap-2"><input type="radio" name="patient_brought_delivery_materials" value="1" required @checked(old('patient_brought_delivery_materials') === '1') class="border-slate-300 text-pink-700">Yes</label>
                                <label class="inline-flex items-center gap-2"><input type="radio" name="patient_brought_delivery_materials" value="0" required @checked(old('patient_brought_delivery_materials') === '0') class="border-slate-300 text-pink-700">No</label>
                            </div>
                            @error('patient_brought_delivery_materials')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </fieldset>
                        <label for="labor_assessment" class="{{ $label }}">Initial labor assessment <span class="font-normal text-slate-500">(optional)</span></label>
                        <textarea id="labor_assessment" name="labor_assessment" rows="3" maxlength="5000" class="{{ $input }}">{{ old('labor_assessment') }}</textarea>
                        @error('labor_assessment')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                        <button class="rounded-lg bg-pink-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-pink-800">Start maternity episode</button>
                    </form>
                @endif
            </div>
        </section>
    @endif

    <section class="mb-6 rounded-xl border bg-white p-5 shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="font-mono text-sm font-medium text-teal-700">{{ $admission->admission_number }} · {{ $admission->patient->hospital_number }}</p>
                <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $admission->patient->full_name }}</h2>
                <p class="mt-1 text-sm text-slate-500">{{ ucfirst($admission->patient->gender) }} · {{ $admission->patient->age }} years · {{ $admission->department->name }} ward</p>
            </div>
            <x-badge :color="$admission->status->color()">{{ $admission->status->label() }}</x-badge>
        </div>
        @if ($admission->patient->allergies)
            <p class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800"><strong>Allergies:</strong> {{ $admission->patient->allergies }}</p>
        @endif
        <dl class="mt-5 grid gap-4 border-t pt-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
            <div><dt class="text-slate-500">Attending doctor</dt><dd class="mt-1 font-medium">{{ $admission->attendingDoctor->name }}</dd></div>
            <div><dt class="text-slate-500">Admitted</dt><dd class="mt-1 font-medium">{{ $admission->admitted_at->format('d M Y, g:i A') }}</dd></div>
            <div><dt class="text-slate-500">Expected discharge</dt><dd class="mt-1 font-medium">{{ $admission->expected_discharge_date?->format('d M Y') ?? 'Not set' }}</dd></div>
            <div><dt class="text-slate-500">Admission reason</dt><dd class="mt-1 font-medium">{{ $admission->admission_reason }}</dd></div>
        </dl>
    </section>

    <div class="grid gap-6 xl:grid-cols-3">
        <div class="space-y-6 xl:col-span-2">
            <section class="rounded-xl border bg-white p-5 shadow-sm">
                <h3 class="font-semibold text-slate-900">Admission assessment and plan</h3>
                <div class="mt-4 grid gap-5 md:grid-cols-2">
                    <div><h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Admission diagnosis</h4><p class="mt-2 whitespace-pre-line text-sm">{{ $admission->admission_diagnosis }}</p></div>
                    <div><h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Initial treatment plan</h4><p class="mt-2 whitespace-pre-line text-sm">{{ $admission->initial_treatment_plan }}</p></div>
                    <div class="md:col-span-2"><h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Consultation notes · linked source</h4><p class="mt-2 whitespace-pre-line text-sm">{{ $visit->clinical_notes ?: 'No additional clinical notes recorded.' }}</p><p class="mt-2 text-xs text-slate-500">Original complaint: {{ $visit->complaint ?: '—' }}</p></div>
                </div>
            </section>

            <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
                <div class="border-b px-5 py-4"><h3 class="font-semibold text-slate-900">Inpatient nursing charts</h3><p class="mt-1 text-sm text-slate-500">Each entry is time-stamped and attributed to the staff member recording or providing care.</p></div>
                @if ($isActive && $canRecordCare)
                    <div class="grid gap-5 border-b bg-slate-50 p-5 lg:grid-cols-2">
                        @if (in_array('sugar_checks', $enabledAdmissionSections, true))
                        <details class="rounded-lg border bg-white p-4" @if (old('reading_type')) open @endif>
                            <summary class="cursor-pointer list-none rounded-lg bg-teal-700 px-3 py-2 text-center text-sm font-semibold text-white">Sugar check</summary>
                            <form method="POST" action="{{ route('admissions.sugar-checks.store', $admission) }}" class="mt-4 space-y-3">
                                @csrf<h4 class="font-semibold">Record blood sugar check</h4>
                                <p class="text-xs text-slate-500">The saved time is recorded automatically.</p>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <label class="{{ $label }}">Test<select name="reading_type" required class="{{ $input }}"><option value="FBS" @selected(old('reading_type') === 'FBS')>FBS</option><option value="RBS" @selected(old('reading_type') === 'RBS')>RBS</option></select></label>
                                    <label class="{{ $label }}">Reading<input name="result" type="number" step="0.01" min="0" max="1000" required value="{{ old('result') }}" class="{{ $input }}"></label>
                                    <label class="{{ $label }}">Unit<select name="unit" required class="{{ $input }}"><option value="mmol/L" @selected(old('unit', 'mmol/L') === 'mmol/L')>mmol/L</option><option value="mg/dL" @selected(old('unit') === 'mg/dL')>mg/dL</option></select></label>
                                </div>
                                <p class="text-xs text-slate-500">@if ($sugarCheckFee > 0) Each saved check adds ₦{{ number_format($sugarCheckFee, 2) }} to the patient’s invoice. @else No fee is configured for this check yet. @endif</p>
                                <button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Save sugar check</button>
                            </form>
                        </details>
                        @endif

                        @if (in_array('fluid_balance', $enabledAdmissionSections, true))
                        <form method="POST" action="{{ route('admissions.fluid-entries.store', $admission) }}" class="space-y-3 rounded-lg border bg-white p-4">
                            @csrf<h4 class="font-semibold">Fluid balance</h4>
                            <p class="text-xs text-slate-500">Fluid intake must match a fluid prescription that pharmacy has paid and dispensed. Output measurements can be recorded directly. Entry time is recorded when saved.</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label class="{{ $label }}">Entry<select id="fluid-flow" name="flow" required class="{{ $input }}"><option value="intake" @selected($fluidDefaultFlow === 'intake') @disabled($fluidPrescriptions->isEmpty())>Intake</option><option value="output" @selected($fluidDefaultFlow === 'output')>Output</option></select></label>
                                <label class="{{ $label }}">Route / output<select name="route_or_output" required class="{{ $input }}"><optgroup label="Intake"><option value="oral">Oral</option><option value="subcutaneous">Subcutaneous</option><option value="gastric">Gastric</option><option value="drip">Drip</option><option value="rectal">Rectal</option><option value="IV">IV</option><option value="IP">IP</option></optgroup><optgroup label="Output"><option value="urine">Urine</option><option value="aspiration">Aspiration</option><option value="vomit">Vomit</option><option value="NG">NG</option><option value="bowels">Bowels</option><option value="other">Other</option></optgroup></select></label>
                                <label id="fluid-prescription-field" class="{{ $label }} sm:col-span-2">Paid, dispensed fluid prescription<select id="fluid-prescription" name="prescription_id" class="{{ $input }}"><option value="">Select prescribed fluid</option>@foreach ($fluidPrescriptions as $prescription)<option value="{{ $prescription->id }}" @selected(old('prescription_id') == $prescription->id)>{{ $prescription->display_name }} · {{ $prescription->dosage }} · {{ $prescription->frequency }}</option>@endforeach</select></label>
                                <label class="{{ $label }}">Quantity (mL)<input name="quantity_ml" type="number" min="1" max="100000" required class="{{ $input }}"></label>
                                <label class="{{ $label }}">Drip rate (drops/min)<input name="drops_per_minute" type="number" min="1" max="300" class="{{ $input }}"></label>
                            </div><button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Add fluid entry</button>
                            <script>
                                (() => {
                                    const flow = document.getElementById('fluid-flow');
                                    const field = document.getElementById('fluid-prescription-field');
                                    const prescription = document.getElementById('fluid-prescription');
                                    const syncFluidPrescription = () => {
                                        const intake = flow.value === 'intake';
                                        field.hidden = !intake;
                                        prescription.required = intake;
                                        prescription.disabled = !intake;
                                    };
                                    flow.addEventListener('change', syncFluidPrescription);
                                    syncFluidPrescription();
                                })();
                            </script>
                        </form>
                        @endif

                        @if (in_array('oxygen', $enabledAdmissionSections, true))
                        <form method="POST" action="{{ route('admissions.oxygen.store', $admission) }}" class="space-y-3 rounded-lg border bg-white p-4">
                            @csrf<h4 class="font-semibold">Oxygen chart and administration</h4>
                            <p class="text-xs text-slate-500">The administration time is recorded automatically when saved.</p>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <label class="{{ $label }}">Oxygen concentrator<select name="concentrator" required class="{{ $input }}"><option value="yes">Used</option><option value="no">Not used</option></select></label>
                                <label class="{{ $label }}">Flow rate<input name="flow_rate" maxlength="40" class="{{ $input }}" placeholder="As prescribed, e.g. L/min"></label>
                                <label class="{{ $label }} sm:col-span-2">Clinical indication / order context<input name="indication" maxlength="1000" class="{{ $input }}" placeholder="Brief reason or emergency order context"></label>
                            </div><p class="text-xs text-slate-500">Each recorded oxygen administration adds the configured flat oxygen fee, regardless of pharmacy stock.</p><button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Record oxygen care</button>
                        </form>
                        @endif

                        @if (in_array('insulin_machine', $enabledAdmissionSections, true))
                        @if ($hasInsulinPrescription || $insulinMachineBlock)
                        <details id="insulin-machine-chart" class="rounded-lg border bg-white p-4" @if (session('open_insulin_machine_chart')) open @endif>
                            <summary class="cursor-pointer list-none rounded-lg bg-teal-700 px-3 py-2 text-center text-sm font-semibold text-white">
                                Insulin machine · {{ $insulinMachineBlock ? $insulinMachineUses->count().'/3 bottles used' : 'no active block' }}
                            </summary>
                            @if ($insulinMachineBlock)
                                <div class="mt-4 space-y-3">
                                    <p class="text-sm font-medium text-slate-800">Block #{{ $insulinMachineBlock->block_number }} · {{ $insulinMachineUses->count() }} of 3 bottle uses recorded</p>
                                    @if (! $insulinMachineBlock->payment_complete)
                                        <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Machine block fee ₦{{ number_format((float) $insulinMachineBlock->fee, 2) }} is on the patient invoice. Payment is required before this insulin chart can be entered.</p>
                                    @elseif ($insulinMachineUses->count() >= 3)
                                        <p class="rounded-lg bg-slate-50 p-3 text-sm text-slate-700">This block is complete. Start the next block when another three bottles are needed.</p>
                                        @if ($isActive && $canRecordCare && $hasInsulinPrescription)
                                            <form method="POST" action="{{ route('admissions.insulin-machine-blocks.store', $admission) }}">
                                                @csrf<button class="rounded-lg border border-teal-700 px-3 py-2 text-sm font-semibold text-teal-700">Start next 3-bottle block</button>
                                            </form>
                                        @endif
                                    @elseif ($isActive && $canRecordCare)
                                        @if ($insulinPrescriptions->isNotEmpty())
                                            <form method="POST" action="{{ route('admissions.insulin-machine-blocks.uses.store', $admission) }}" class="space-y-3 border-t pt-3">
                                                @csrf
                                                <label class="{{ $label }}">Paid, dispensed insulin order<select name="prescription_id" required class="{{ $input }}"><option value="">Select insulin prescription</option>@foreach ($insulinPrescriptions as $prescription)<option value="{{ $prescription->id }}">{{ $prescription->display_name }} · {{ $prescription->dosage }} · {{ $prescription->frequency }}</option>@endforeach</select></label>
                                                <label class="{{ $label }}">Bottle label / batch (optional)<input name="bottle_label" maxlength="100" class="{{ $input }}"></label>
                                                <p class="text-xs text-slate-500">Opening a bottle is recorded now. Record each administered dose in the linked nursing insulin chart.</p>
                                                <button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Record insulin bottle use</button>
                                            </form>
                                        @else
                                            <p class="rounded-lg bg-slate-50 p-3 text-sm text-slate-700">A paid and dispensed insulin prescription is required before opening a bottle.</p>
                                        @endif
                                    @endif
                                    @if ($insulinMachineUses->isNotEmpty())
                                        <ul class="space-y-2 border-t pt-3 text-sm">
                                            @foreach ($insulinMachineUses as $use)
                                                <li class="rounded-lg bg-slate-50 p-3"><strong>{{ $use->prescription->drug->display_name }}</strong>@if ($use->bottle_label) · {{ $use->bottle_label }}@endif <span class="text-slate-500">· {{ $use->opened_at->format('d M Y, g:i A') }} · {{ $use->opener->name }}</span></li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @else
                                <div class="mt-4 space-y-3">
                                    <p class="text-sm text-slate-600">A machine block covers up to 3 insulin bottles. Its invoice must be paid before a bottle can be opened or an insulin dose recorded.</p>
                                    @if ($isActive && $canRecordCare && $hasInsulinPrescription)
                                        <p class="text-xs text-slate-500">Block fee: ₦{{ number_format($insulinMachineFee, 2) }}</p>
                                        <form method="POST" action="{{ route('admissions.insulin-machine-blocks.store', $admission) }}">
                                            @csrf<button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Start insulin machine block</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                        </details>
                        @else
                            <div id="insulin-machine-chart" class="rounded-lg border border-slate-200 bg-slate-100 p-4 text-slate-500">
                                <p class="text-center text-sm font-semibold">Insulin machine · inactive</p>
                                <p class="mt-2 text-center text-xs">The machine chart becomes available after a doctor adds an insulin prescription.</p>
                            </div>
                        @endif
                        @endif
                    </div>
                @endif
                <div class="grid divide-y lg:grid-cols-2 lg:divide-x lg:divide-y-0">
                    @if (in_array('sugar_checks', $enabledAdmissionSections, true) && $admission->sugarChecks->isNotEmpty())
                        <div class="p-5">
                            <h4 class="mb-3 text-sm font-semibold text-slate-700">Sugar checks</h4>
                            <div class="space-y-2">
                                @foreach ($admission->sugarChecks as $check)
                                    <p class="rounded-lg bg-slate-50 p-3 text-sm"><strong>{{ $check->reading_type }}:</strong> {{ $check->result }} {{ $check->unit }} <span class="text-slate-500">· {{ $check->checked_at->format('d M Y, g:i A') }} · {{ $check->checker->name }}</span></p>
                                @endforeach
                            </div>
                        </div>
                    @endif
                    @if (in_array('fluid_balance', $enabledAdmissionSections, true))
                    <div class="p-5">
                        <h4 class="mb-3 text-sm font-semibold text-slate-700">Fluid intake and output · mL</h4>
                        <div class="space-y-2">
                            @forelse ($admission->fluidEntries as $entry)
                                <p class="rounded-lg bg-slate-50 p-3 text-sm">
                                    <strong>{{ ucfirst($entry->flow) }} · {{ $entry->route_or_output }}:</strong> {{ number_format($entry->quantity_ml) }} mL
                                    @if ($entry->prescription?->drug?->display_name ?? $entry->fluid_type)
                                        · {{ $entry->prescription?->drug?->display_name ?? $entry->fluid_type }}
                                    @endif
                                    @if ($entry->drops_per_minute)
                                        · {{ $entry->drops_per_minute }} drops/min
                                    @endif
                                    <span class="text-slate-500">· {{ $entry->recorded_at->format('d M Y, g:i A') }} · {{ $entry->recorder->name }}</span>
                                </p>
                            @empty
                                <p class="text-sm text-slate-500">No fluid entries recorded.</p>
                            @endforelse
                        </div>
                    </div>
                    @endif
                    @if (in_array('oxygen', $enabledAdmissionSections, true))
                    <div class="border-t p-5">
                        <h4 class="mb-3 text-sm font-semibold text-slate-700">Oxygen administrations</h4>
                        <div class="space-y-2">
                            @forelse ($admission->oxygenAdministrations as $oxygen)
                                <p class="rounded-lg bg-slate-50 p-3 text-sm">
                                    <strong>{{ $oxygen->concentrator === 'yes' ? 'Concentrator used' : 'Oxygen documented' }}</strong>
                                    @if ($oxygen->flow_rate)
                                        · {{ $oxygen->flow_rate }}
                                    @endif
                                    @if ($oxygen->indication)
                                        · {{ $oxygen->indication }}
                                    @endif
                                    <span class="text-slate-500">· {{ $oxygen->administered_at->format('d M Y, g:i A') }} · {{ $oxygen->nurse->name }}</span>
                                </p>
                            @empty
                                <p class="text-sm text-slate-500">No oxygen entries recorded.</p>
                            @endforelse
                        </div>
                    </div>
                    @endif
                    @if (in_array('nebulizer', $enabledAdmissionSections, true))
                    <div class="border-t p-5">
                        <h4 class="mb-3 text-sm font-semibold text-slate-700">Nebulizer machine uses</h4>
                        <div class="space-y-2">
                            @forelse ($admission->nebulizerUses as $use)
                                <p class="rounded-lg bg-slate-50 p-3 text-sm">
                                    <strong>Use #{{ $use->usage_number }}</strong>
                                    @if ($use->billable_block)
                                        · New fee block billed
                                    @endif
                                    <span class="text-slate-500">· {{ $use->used_at->format('d M Y, g:i A') }} · {{ $use->recorder->name }}</span>
                                </p>
                            @empty
                                <p class="text-sm text-slate-500">No machine uses recorded.</p>
                            @endforelse
                        </div>
                    </div>
                    @endif
                </div>
            </section>

            <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
                <div class="border-b px-5 py-4">
                    <h3 class="font-semibold text-slate-900">Inpatient observations</h3>
                    <p class="mt-1 text-sm text-slate-500">Record each set of bedside vitals with its own time and nurse. Consultation triage vitals remain in the source visit.</p>
                </div>
                @if ($isActive && auth()->user()->hasRole('admin', 'nurse'))
                    <form method="POST" action="{{ route('admissions.vitals.store', $admission) }}" class="grid gap-4 border-b bg-slate-50 p-5 sm:grid-cols-2 lg:grid-cols-4">
                        @csrf
                        <label class="{{ $label }}">Temperature (°C) <span class="text-red-600">*</span><input name="temperature" type="number" step="0.1" min="30" max="45" required value="{{ old('temperature') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Pulse (bpm) <span class="text-red-600">*</span><input name="pulse" type="number" min="20" max="250" required value="{{ old('pulse') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Respiratory rate<input name="respiratory_rate" type="number" min="5" max="80" value="{{ old('respiratory_rate') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Oxygen saturation (%)<input name="spo2" type="number" min="50" max="100" value="{{ old('spo2') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Systolic blood pressure<input name="bp_systolic" type="number" min="50" max="300" value="{{ old('bp_systolic') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Diastolic blood pressure<input name="bp_diastolic" type="number" min="30" max="200" value="{{ old('bp_diastolic') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Weight (kg)<input name="weight" type="number" step="0.01" min="0.5" max="400" value="{{ old('weight') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Height (cm)<input name="height" type="number" step="0.01" min="20" max="250" value="{{ old('height') }}" class="{{ $input }}"></label>
                        <label class="{{ $label }} sm:col-span-2 lg:col-span-3">Observation note<textarea name="notes" rows="2" maxlength="1000" class="{{ $input }}" placeholder="Optional context or action taken">{{ old('notes') }}</textarea></label>
                        <div class="flex items-end justify-end"><button class="w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">Record vitals</button></div>
                        @foreach (['temperature', 'pulse', 'respiratory_rate', 'spo2', 'bp_systolic', 'bp_diastolic', 'weight', 'height', 'notes'] as $field)
                            @error($field)<p class="text-sm text-red-600 sm:col-span-2 lg:col-span-4">{{ $message }}</p>@enderror
                        @endforeach
                    </form>
                @endif
                <div class="divide-y divide-slate-100">
                    @forelse ($admission->vitals as $vital)
                        <article class="p-5">
                            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-semibold text-slate-900">{{ $vital->recorded_at->format('D, d M Y · g:i A') }}</p>
                                <p class="text-xs text-slate-500">Recorded by {{ $vital->recorder->name }}</p>
                            </div>
                            <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4 lg:grid-cols-7">
                                <div><dt class="text-xs text-slate-500">Temperature</dt><dd class="font-semibold">{{ number_format((float) $vital->temperature, 1) }} °C</dd></div>
                                <div><dt class="text-xs text-slate-500">Pulse</dt><dd class="font-semibold">{{ $vital->pulse }} bpm</dd></div>
                                <div><dt class="text-xs text-slate-500">Respiratory rate</dt><dd class="font-semibold">{{ $vital->respiratory_rate ?? '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Oxygen saturation</dt><dd class="font-semibold">{{ $vital->spo2 ? $vital->spo2.'%' : '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Blood pressure</dt><dd class="font-semibold">{{ $vital->blood_pressure ?? '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Weight</dt><dd class="font-semibold">{{ $vital->weight ? $vital->weight.' kg' : '—' }}</dd></div>
                                <div><dt class="text-xs text-slate-500">Height</dt><dd class="font-semibold">{{ $vital->height ? $vital->height.' cm' : '—' }}</dd></div>
                            </dl>
                            @if ($vital->notes)<p class="mt-3 whitespace-pre-line rounded-lg bg-slate-50 p-3 text-sm text-slate-700">{{ $vital->notes }}</p>@endif
                        </article>
                    @empty
                        <p class="px-5 py-8 text-center text-sm text-slate-500">No inpatient observations have been recorded yet.</p>
                    @endforelse
                </div>
            </section>

            <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
                <div class="border-b px-5 py-4"><h3 class="font-semibold text-slate-900">Inpatient progress notes</h3><p class="mt-1 text-sm text-slate-500">Clinical and nursing notes are time-stamped and remain part of this admission record.</p></div>
                @if ($isActive && auth()->user()->hasRole('doctor', 'nurse'))
                    <form method="POST" action="{{ route('admissions.notes.store', $admission) }}" class="border-b bg-slate-50 p-5">
                        @csrf
                        <label class="{{ $label }}">{{ auth()->user()->hasRole('nurse') ? 'Nursing progress note' : 'Medical progress note' }} <span class="text-red-600">*</span><textarea name="note" rows="3" required maxlength="5000" class="{{ $input }}" placeholder="Record the relevant inpatient update and care provided">{{ old('note') }}</textarea></label>
                        @error('note')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        <div class="mt-3 flex justify-end"><button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Add progress note</button></div>
                    </form>
                @endif
                <ol class="divide-y divide-slate-100">
                    @forelse ($admission->notes as $note)
                        <li class="flex gap-3 p-5">
                            <span class="mt-1 h-2.5 w-2.5 shrink-0 rounded-full {{ $note->note_type === 'nursing' ? 'bg-slate-400' : 'bg-teal-600' }}"></span>
                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2"><p class="text-sm font-semibold text-slate-900">{{ $note->note_type === 'nursing' ? 'Nursing note' : 'Medical note' }} · {{ $note->author->name }}</p><time class="text-xs text-slate-500">{{ $note->created_at->format('d M Y, g:i A') }}</time></div>
                                <p class="mt-2 whitespace-pre-line text-sm text-slate-700">{{ $note->note }}</p>
                            </div>
                        </li>
                    @empty
                        <li class="px-5 py-8 text-center text-sm text-slate-500">No inpatient progress notes have been recorded yet.</li>
                    @endforelse
                </ol>
            </section>

            <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b px-5 py-4">
                    <div><h3 class="font-semibold text-slate-900">Investigations and results</h3><p class="mt-1 text-sm text-slate-500">Results remain connected to the consultation and route to the attending doctor for review.</p></div>
                    @if ($pendingResults->isNotEmpty())<span class="rounded-full bg-amber-50 px-3 py-1 text-xs font-semibold text-amber-800">{{ $pendingResults->count() }} to review</span>@endif
                </div>
                <div class="divide-y divide-slate-100">
                    @forelse ($visit->labRequests as $lab)
                        <article class="p-5">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h4 class="font-medium text-slate-900">{{ $lab->test?->name ?? 'Laboratory test' }}</h4>
                                    <p class="mt-1 text-xs text-slate-500">{{ $lab->status->label() }}@if ($lab->completed_at) · completed {{ $lab->completed_at->format('d M Y, g:i A') }} by {{ $lab->processor?->name ?? 'laboratory' }}@endif</p>
                                </div>
                                @if ($lab->status === \App\Enums\WorkStatus::Completed)
                                    @if ($lab->result_reviewed_at)
                                        <span class="rounded-full bg-green-50 px-2.5 py-1 text-xs font-medium text-green-800">Reviewed {{ $lab->result_reviewed_at->format('d M Y') }} by {{ $lab->resultReviewer?->name ?? 'doctor' }}</span>
                                    @else
                                        <span class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-800">Awaiting doctor review</span>
                                    @endif
                                @endif
                            </div>
                            @if ($lab->result)
                                <div class="mt-3 rounded-lg bg-slate-50 p-4"><p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Result</p><p class="mt-2 whitespace-pre-line text-sm text-slate-800">{{ $lab->result }}</p></div>
                            @endif
                            @if ($lab->attachments->isNotEmpty())
                                <ul class="mt-3 space-y-1 text-sm">@foreach ($lab->attachments as $attachment)<li><a href="{{ route('lab.attachments.show', $attachment) }}" class="font-medium text-teal-700 hover:underline">{{ $attachment->original_name }}</a></li>@endforeach</ul>
                            @endif
                            @if ($canManage && $lab->status === \App\Enums\WorkStatus::Completed && ! $lab->result_reviewed_at)
                                <form method="POST" action="{{ route('admissions.lab-results.review', [$admission, $lab]) }}" class="mt-4 rounded-lg border border-teal-100 bg-teal-50/50 p-4">
                                    @csrf
                                    <label class="{{ $label }}">Doctor’s review note <span class="font-normal text-slate-500">(optional)</span><textarea name="review_note" rows="2" maxlength="5000" class="{{ $input }}" placeholder="Record the clinical interpretation or next action"></textarea></label>
                                    <div class="mt-3 flex justify-end"><button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800">Mark reviewed</button></div>
                                </form>
                            @elseif ($lab->result_review_note)
                                <p class="mt-3 rounded-lg bg-slate-50 p-3 text-sm"><strong>Doctor’s review note:</strong> {{ $lab->result_review_note }}</p>
                            @endif
                        </article>
                    @empty
                        <p class="px-5 py-10 text-center text-sm text-slate-500">No laboratory investigations are linked to this admission.</p>
                    @endforelse
                </div>
            </section>

            <section class="overflow-hidden rounded-xl border bg-white shadow-sm">
                <div class="border-b px-5 py-4"><h3 class="font-semibold text-slate-900">Inpatient medication orders</h3><p class="mt-1 text-sm text-slate-500">Consultation and inpatient orders stay on the linked visit, so pharmacy and ward nursing can follow them through dispensing and administration.</p></div>
                @if ($isActive && $canPrescribe)
                    <form method="POST" action="{{ route('admissions.prescriptions.store', $admission) }}" class="grid gap-4 border-b bg-slate-50 p-5 sm:grid-cols-2">
                        @csrf
                        <div class="sm:col-span-2">
                            @if ($prescriptionFulfillmentMode === 'external')
                                <label class="{{ $label }}">Medication <span class="text-red-600">*</span><input name="medication_name" required maxlength="150" value="{{ old('medication_name') }}" placeholder="Medication name, strength, and form" class="{{ $input }}"></label>
                                @error('medication_name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                            @else
                                <label class="{{ $label }}">Medicine or injection <span class="text-red-600">*</span>
                                    <select name="drug_id" required class="{{ $input }}">
                                        <option value="">Select medicine</option>
                                        @foreach ($drugs as $drug)
                                            <option value="{{ $drug->id }}" @selected(old('drug_id') == $drug->id)>{{ $drug->display_name }} · {{ $drug->available_quantity }} available</option>
                                        @endforeach
                                    </select>
                                </label>
                                @error('drug_id')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                                @if ($drugs->isEmpty())<p class="mt-1 text-sm text-amber-700">No active medicines with available stock are in the catalogue.</p>@endif
                            @endif
                        </div>
                        <label class="{{ $label }}">Dose <span class="text-red-600">*</span><input name="dosage" required maxlength="100" value="{{ old('dosage') }}" placeholder="e.g. 500 mg or 1 vial" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Frequency <span class="text-red-600">*</span><select name="frequency" required class="{{ $input }}">@foreach (['Once daily', 'Twice daily', 'Three times daily', 'Four times daily', 'At night', 'When required'] as $frequency)<option @selected(old('frequency') === $frequency)>{{ $frequency }}</option>@endforeach</select></label>
                        <label class="{{ $label }}">Duration <span class="text-red-600">*</span><input name="duration" required maxlength="100" value="{{ old('duration') }}" placeholder="e.g. 3 days" class="{{ $input }}"></label>
                        <label class="{{ $label }}">Quantity for pharmacy <span class="text-red-600">*</span><input name="quantity" type="number" min="1" max="1000" required value="{{ old('quantity') }}" class="{{ $input }}">@error('quantity')<span class="mt-1 block text-red-600">{{ $message }}</span>@enderror</label>
                        <label class="{{ $label }} sm:col-span-2">Order instructions / administration route<input name="instructions" maxlength="255" value="{{ old('instructions') }}" placeholder="e.g. IV, dilute as directed; include relevant nursing instructions" class="{{ $input }}"></label>
                        @if ($prescriptionFulfillmentMode === 'external')
                            <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-2">This external prescription will remain in the inpatient history and can be printed for the patient. It will not be sent to hospital pharmacy or administered by ward nursing.</div>
                        @else
                        <div class="rounded-lg border border-teal-200 bg-white p-4 sm:col-span-2">
                            <label class="flex items-start gap-3 text-sm">
                                <input type="checkbox" name="requires_in_facility_administration" value="1" @checked(old('requires_in_facility_administration', true)) class="mt-0.5 rounded border-slate-300 text-teal-700 focus:ring-teal-600">
                                <span><span class="font-semibold text-slate-900">Nurse to administer in this ward</span><span class="mt-1 block text-xs text-slate-500">Pharmacy must dispense the order first. The assigned ward nursing team will then record each administration.</span></span>
                            </label>
                            <label class="{{ $label }} mt-3 block max-w-xs">Number of nursing administrations<input name="required_administration_count" type="number" min="1" max="100" value="{{ old('required_administration_count', 1) }}" class="{{ $input }}"></label>
                            @error('required_administration_count')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif
                        <div class="sm:col-span-2 flex justify-end"><button class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">Add inpatient order</button></div>
                    </form>
                @endif
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm">
                        <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500"><tr><th class="px-4 py-3">Medicine</th><th class="px-4 py-3">Directions</th><th class="px-4 py-3">Dispensing</th><th class="px-4 py-3">Nursing doses</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($visit->prescriptions as $prescription)
                                <tr><td class="px-4 py-3 font-medium">{{ $prescription->display_name }}@if (($prescription->fulfillment_mode ?? 'in_house') === 'external')<a class="ml-2 text-xs font-medium text-teal-700 hover:underline" target="_blank" href="{{ route('consultations.prescriptions.print', [$visit, $prescription]) }}">Print</a>@endif</td><td class="px-4 py-3">{{ $prescription->dosage }} · {{ $prescription->frequency }} · {{ $prescription->duration }}</td><td class="px-4 py-3">{{ ($prescription->fulfillment_mode ?? 'in_house') === 'external' ? 'External prescription' : $prescription->status->label() }}</td><td class="px-4 py-3">{{ $prescription->requires_in_facility_administration ? $prescription->administrations->where('status', 'administered')->count().' / '.$prescription->required_administration_count : 'Not required' }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="px-4 py-8 text-center text-slate-500">No medication orders are linked to this consultation.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t p-5">
                    <div class="mb-3"><h4 class="font-semibold text-slate-900">Insulin administration chart</h4><p class="mt-1 text-sm text-slate-500">Record bottle openings in the insulin machine chart above. Nurses record each dose, route, and site through the linked nursing care form after the machine block and insulin prescription are paid and dispensed.</p></div>
                    <div class="overflow-x-auto"><table class="min-w-full divide-y divide-slate-200 text-sm"><thead class="bg-slate-50 text-left text-xs uppercase text-slate-500"><tr><th class="px-3 py-2">Date / time</th><th class="px-3 py-2">Insulin type</th><th class="px-3 py-2">Route</th><th class="px-3 py-2">Dose</th><th class="px-3 py-2">Nurse</th></tr></thead><tbody class="divide-y divide-slate-100">
                        @php $insulinRecords = $visit->prescriptions->filter(fn($rx) => str_contains(strtolower($rx->display_name), 'insulin'))->flatMap(fn($rx) => $rx->administrations->where('status', 'administered')->map(fn($entry) => ['rx' => $rx, 'entry' => $entry]))->sortByDesc(fn($item) => $item['entry']->administered_at); @endphp
                        @forelse($insulinRecords as $item)<tr><td class="px-3 py-2">{{ $item['entry']->administered_at?->format('d M Y, g:i A') ?? '—' }}</td><td class="px-3 py-2">{{ $item['rx']->display_name }}</td><td class="px-3 py-2">{{ $item['entry']->route ?: '—' }}</td><td class="px-3 py-2">{{ $item['entry']->dose ?: $item['rx']->dosage }}</td><td class="px-3 py-2">{{ $item['entry']->nurse?->name ?? '—' }}</td></tr>@empty<tr><td colspan="5" class="px-3 py-6 text-center text-slate-500">No insulin administrations recorded. Use the linked nursing care workflow to record an administered prescription.</td></tr>@endforelse
                    </tbody></table></div>
                </div>
            </section>
        </div>

        <aside class="space-y-6">
            @if ($isActive && $canManage)
                <section class="rounded-xl border border-teal-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-slate-900">Complete discharge</h3>
                    <p class="mt-1 text-sm text-slate-500">Record the clinical outcome and continuity plan before closing this inpatient stay.</p>
                    @if ($unresolvedResults->isNotEmpty())
                        <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ $unresolvedResults->count() }} investigation(s) are outstanding or need review. Record a follow-up owner and plan below.</div>
                    @endif
                    <form method="POST" action="{{ route('admissions.discharge', $admission) }}" class="mt-4 space-y-4">
                        @csrf
                        <label class="{{ $label }}">Discharge diagnosis <span class="text-red-600">*</span><textarea name="discharge_diagnosis" rows="2" required maxlength="2000" class="{{ $input }}">{{ old('discharge_diagnosis', $admission->discharge_diagnosis) }}</textarea></label>
                        <label class="{{ $label }}">Discharge summary <span class="text-red-600">*</span><textarea name="discharge_summary" rows="4" required maxlength="10000" class="{{ $input }}" placeholder="Clinical course and condition at discharge">{{ old('discharge_summary', $admission->discharge_summary) }}</textarea></label>
                        <label class="{{ $label }}">Medication reconciliation / discharge medicines <span class="text-red-600">*</span><textarea name="discharge_medications" rows="3" required maxlength="5000" class="{{ $input }}" placeholder="Include the discharge medication plan or state no changes">{{ old('discharge_medications', $admission->discharge_medications) }}</textarea></label>
                        <label class="{{ $label }}">Follow-up plan and return precautions <span class="text-red-600">*</span><textarea name="follow_up_instructions" rows="3" required maxlength="5000" class="{{ $input }}">{{ old('follow_up_instructions', $admission->follow_up_instructions) }}</textarea></label>
                        <label class="{{ $label }}">Instructions to share with the patient <span class="text-red-600">*</span><textarea name="patient_discharge_instructions" rows="3" required maxlength="5000" class="{{ $input }}" placeholder="Patient-facing discharge message for the portal">{{ old('patient_discharge_instructions', $admission->patient_discharge_instructions) }}</textarea></label>
                        @if ($unresolvedResults->isNotEmpty())
                            <label class="{{ $label }}">Outstanding results follow-up <span class="text-red-600">*</span><textarea name="pending_results_plan" rows="3" required maxlength="5000" class="{{ $input }}" placeholder="Who will review pending results and how will the patient be contacted?">{{ old('pending_results_plan', $admission->pending_results_plan) }}</textarea></label>
                        @endif
                        <button onclick="return confirm('Complete discharge and close this inpatient admission?')" class="w-full rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">Discharge patient</button>
                    </form>
                    <details class="mt-6 rounded-lg border border-amber-200 bg-amber-50 p-4">
                        <summary class="cursor-pointer font-semibold text-amber-950">Discharge against medical advice (DAMA)</summary>
                        <p class="mt-2 text-sm text-amber-900">Complete the discussion and witness details before closing the admission. This creates a saved, printable record. Compare its wording with your approved hospital form before using it as the official form.</p>
                        <form method="POST" enctype="multipart/form-data" action="{{ route('admissions.dama.store', $admission) }}" class="mt-4 space-y-3">
                            @csrf
                            <label class="{{ $label }}">Patient or representative name<input name="patient_or_representative" required maxlength="150" class="{{ $input }}"></label>
                            <label class="{{ $label }}">Relationship to patient<input name="relationship" maxlength="100" placeholder="If representative" class="{{ $input }}"></label>
                            <label class="{{ $label }}">Reason for leaving <span class="text-red-600">*</span><textarea name="reason" required maxlength="5000" rows="3" class="{{ $input }}"></textarea></label>
                            <label class="{{ $label }}">Risks, alternatives, and return advice discussed <span class="text-red-600">*</span><textarea name="risks_explained" required maxlength="5000" rows="4" class="{{ $input }}"></textarea></label>
                            <label class="{{ $label }}">Recommended next steps and urgent return instructions <span class="text-red-600">*</span><textarea name="follow_up_advice" required maxlength="5000" rows="3" class="{{ $input }}"></textarea></label>
                            <label class="{{ $label }}">Additional notes<textarea name="additional_notes" maxlength="5000" rows="2" class="{{ $input }}"></textarea></label>
                            <div class="rounded-lg border bg-white p-3"><h4 class="text-sm font-semibold">Witness 1 · required</h4><label class="{{ $label }} mt-2">Name<input name="witnesses[0][name]" required maxlength="150" class="{{ $input }}"></label><label class="{{ $label }} mt-2">Witness image<input name="witnesses[0][image]" type="file" accept="image/jpeg,image/png,image/webp" required class="{{ $input }}"></label></div>
                            <div class="rounded-lg border bg-white p-3"><h4 class="text-sm font-semibold">Witness 2 · optional</h4><label class="{{ $label }} mt-2">Name<input name="witnesses[1][name]" maxlength="150" class="{{ $input }}"></label><label class="{{ $label }} mt-2">Witness image<input name="witnesses[1][image]" type="file" accept="image/jpeg,image/png,image/webp" class="{{ $input }}"></label></div>
                            <button onclick="return confirm('Save the DAMA record and close this admission?')" class="w-full rounded-lg bg-amber-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-amber-800">Record DAMA discharge</button>
                        </form>
                    </details>
                    <details class="mt-6 rounded-lg border border-red-200 bg-white p-4">
                        <summary class="cursor-pointer font-semibold text-red-900">Record in-hospital death</summary>
                        <p class="mt-2 text-sm text-slate-600">This records the clinical death event and closes the admission. The time is recorded automatically. After saving, an assigned ward doctor can issue a numbered hospital death certificate.</p>
                        <form method="POST" action="{{ route('admissions.declare-deceased', $admission) }}" class="mt-4 space-y-3">
                            @csrf
                            <label class="{{ $label }}">Cause or clinical circumstances of death <span class="text-red-600">*</span><textarea name="cause_of_death" required minlength="2" maxlength="5000" rows="3" class="{{ $input }}">{{ old('cause_of_death') }}</textarea></label>
                            <label class="{{ $label }}">Clinical summary and actions taken <span class="text-red-600">*</span><textarea name="death_clinical_summary" required minlength="2" maxlength="10000" rows="4" class="{{ $input }}" placeholder="Document the circumstances, assessment, and care provided.">{{ old('death_clinical_summary') }}</textarea></label>
                            <label class="{{ $label }}">What happens next?<select id="death-disposition" name="disposition" required class="{{ $input }}"><option value="mortuary_transfer" @selected(old('disposition', 'mortuary_transfer') === 'mortuary_transfer')>Transfer to hospital mortuary</option><option value="direct_family_release" @selected(old('disposition') === 'direct_family_release')>Release directly to family / authorized representative</option></select></label>
                            <div id="death-family-release" class="hidden space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                                <p class="text-xs text-slate-600">Record who received the patient and the authority for direct release. No mortuary custody or storage is recorded for this option.</p>
                                <label class="{{ $label }}">Recipient name <span class="text-red-600">*</span><input name="released_to" value="{{ old('released_to') }}" maxlength="150" class="{{ $input }}"></label>
                                <label class="{{ $label }}">Relationship to patient <span class="text-red-600">*</span><input name="recipient_relationship" value="{{ old('recipient_relationship') }}" maxlength="100" class="{{ $input }}"></label>
                                <label class="{{ $label }}">Recipient ID / reference<input name="recipient_id_reference" value="{{ old('recipient_id_reference') }}" maxlength="120" class="{{ $input }}"></label>
                                <label class="{{ $label }}">Release authority / document reference <span class="text-red-600">*</span><input name="release_authority" value="{{ old('release_authority') }}" maxlength="150" class="{{ $input }}"></label>
                                <label class="{{ $label }}">Release note<textarea name="release_note" maxlength="2000" rows="2" class="{{ $input }}">{{ old('release_note') }}</textarea></label>
                            </div>
                            <button onclick="return confirm('Record this patient as deceased and close the admission? This action cannot be undone.')" class="w-full rounded-lg bg-red-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-red-800">Declare deceased and close admission</button>
                        </form>
                        <script>
                            (() => {
                                const disposition = document.getElementById('death-disposition');
                                const familyFields = document.getElementById('death-family-release');
                                const inputs = familyFields.querySelectorAll('input:not([name="recipient_id_reference"]), textarea');
                                const syncFamilyFields = () => {
                                    const direct = disposition.value === 'direct_family_release';
                                    familyFields.classList.toggle('hidden', !direct);
                                    inputs.forEach((input) => { input.required = direct && input.name !== 'release_note'; });
                                };
                                disposition.addEventListener('change', syncFamilyFields);
                                syncFamilyFields();
                            })();
                        </script>
                    </details>
                </section>
            @elseif ($admission->status->value === 'deceased')
                @php($deathCase = $admission->visit->mortuaryCase)
                <section class="rounded-xl border border-red-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-red-950">In-hospital death record</h3>
                    @if ($deathCase)
                        <dl class="mt-4 space-y-4 text-sm">
                            <div><dt class="font-medium text-slate-500">Time recorded</dt><dd class="mt-1">{{ $deathCase->deceased_at->format('d M Y, g:i A') }}</dd></div>
                            <div><dt class="font-medium text-slate-500">Declared by</dt><dd class="mt-1">{{ $deathCase->declaredBy?->name ?? $deathCase->openedBy?->name ?? '—' }}</dd></div>
                            <div><dt class="font-medium text-slate-500">Cause / clinical circumstances</dt><dd class="mt-1 whitespace-pre-line">{{ $deathCase->cause_of_death ?: 'Not recorded' }}</dd></div>
                            <div><dt class="font-medium text-slate-500">Clinical summary and actions</dt><dd class="mt-1 whitespace-pre-line">{{ $deathCase->death_clinical_summary ?: $deathCase->handoff_note ?: 'Not recorded' }}</dd></div>
                            @if ($deathCase->release_route === 'direct_family_release')
                                <div class="rounded-lg bg-green-50 p-3"><dt class="font-semibold text-green-950">Released directly to family / authorized representative</dt><dd class="mt-1">{{ $deathCase->released_to }} · {{ $deathCase->recipient_relationship }} · {{ $deathCase->released_at?->format('d M Y, g:i A') }}</dd><dd class="mt-1 text-xs">Authority: {{ $deathCase->release_authority }}@if ($deathCase->recipient_id_reference) · ID/reference: {{ $deathCase->recipient_id_reference }}@endif</dd></div>
                            @else
                                <div class="rounded-lg bg-amber-50 p-3"><dt class="font-semibold text-amber-950">Mortuary transfer</dt><dd class="mt-1">Case {{ $deathCase->case_number }} · {{ $deathCase->status === 'received' ? 'Received into mortuary custody' : 'Awaiting mortuary receipt' }}</dd></div>
                            @endif
                        </dl>
                        @if ($deathCase->death_certificate_issued_at)
                            <div class="mt-5 rounded-lg border border-teal-200 bg-teal-50 p-4">
                                <h4 class="font-semibold text-teal-950">Hospital death certificate issued</h4>
                                <p class="mt-1 text-sm text-teal-900">{{ $deathCase->death_certificate_number }} · {{ $deathCase->death_certificate_issued_at->format('d M Y, g:i A') }} · {{ $deathCase->death_certificate_issuer_name }}</p>
                                @if ($canManage)
                                    <a href="{{ route('admissions.death-certificate.download', $admission) }}" class="mt-3 inline-flex rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white hover:bg-teal-800">Download death certificate PDF</a>
                                @endif
                            </div>
                        @elseif (auth()->user()->hasRole('doctor') && $canManage)
                            <details class="mt-5 rounded-lg border border-teal-200 bg-teal-50 p-4">
                                <summary class="cursor-pointer font-semibold text-teal-950">Issue hospital death certificate</summary>
                                <p class="mt-2 text-sm text-slate-600">Review the certified cause and enter your professional registration number. Issuance is recorded under your staff account and cannot be edited afterward.</p>
                                <form method="POST" action="{{ route('admissions.death-certificate.issue', $admission) }}" class="mt-4 space-y-3">
                                    @csrf
                                    <label class="{{ $label }}">Certifying doctor's professional registration number <span class="text-red-600">*</span><input name="registration_number" value="{{ old('registration_number') }}" required maxlength="100" class="{{ $input }}" placeholder="e.g. MDCN registration number">@error('registration_number')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror</label>
                                    <label class="{{ $label }}">Certified cause of death <span class="text-red-600">*</span><textarea name="certified_cause" required minlength="2" maxlength="5000" rows="4" class="{{ $input }}" placeholder="Enter the cause as it should appear on the certificate">{{ old('certified_cause', $deathCase->cause_of_death) }}</textarea>@error('certified_cause')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror</label>
                                    <label class="{{ $label }}">Other significant conditions<textarea name="other_conditions" maxlength="5000" rows="3" class="{{ $input }}">{{ old('other_conditions') }}</textarea>@error('other_conditions')<span class="mt-1 block text-sm text-red-600">{{ $message }}</span>@enderror</label>
                                    <button onclick="return confirm('Issue and permanently record this hospital death certificate?')" class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800">Issue and download certificate</button>
                                </form>
                            </details>
                        @endif
                        @if (auth()->user()->canAccessMortuary())<a href="{{ route('mortuary.show', $deathCase) }}" class="mt-4 inline-flex rounded-lg border border-teal-700 px-3 py-2 text-sm font-medium text-teal-700 hover:bg-teal-50">Open mortuary case</a>@endif
                    @else
                        <p class="mt-2 text-sm text-amber-800">This admission is marked deceased, but no linked death record was found. Contact an administrator.</p>
                    @endif
                </section>
            @elseif (! $isActive)
                <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h3 class="font-semibold text-slate-900">Discharge record</h3>
                    <p class="mt-1 text-sm text-slate-500">{{ $admission->discharged_at?->format('d M Y, g:i A') }} · {{ $admission->dischargedBy?->name ?? '—' }}</p>
                    <dl class="mt-4 space-y-4 text-sm">
                        <div><dt class="font-medium text-slate-500">Discharge diagnosis</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->discharge_diagnosis }}</dd></div>
                        <div><dt class="font-medium text-slate-500">Clinical summary</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->discharge_summary }}</dd></div>
                        <div><dt class="font-medium text-slate-500">Discharge medicines</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->discharge_medications }}</dd></div>
                        <div><dt class="font-medium text-slate-500">Follow-up instructions</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->follow_up_instructions }}</dd></div>
                        <div><dt class="font-medium text-slate-500">Instructions shared with patient</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->patient_discharge_instructions }}</dd></div>
                        @if ($admission->pending_results_plan)<div><dt class="font-medium text-slate-500">Outstanding results plan</dt><dd class="mt-1 whitespace-pre-line">{{ $admission->pending_results_plan }}</dd></div>@endif
                    </dl>
                    @if ($admission->damaRecord)
                        <div class="mt-5 rounded-lg border border-amber-200 bg-amber-50 p-4">
                            <h4 class="font-semibold text-amber-950">Discharged against medical advice</h4>
                            <p class="mt-1 text-sm text-amber-900">Completed {{ $admission->damaRecord->completed_at->format('d M Y, g:i A') }} by {{ $admission->damaRecord->clinician->name }}</p>
                            <p class="mt-3 text-sm"><strong>Patient / representative:</strong> {{ $admission->damaRecord->patient_or_representative }}@if($admission->damaRecord->relationship) · {{ $admission->damaRecord->relationship }}@endif</p>
                            <p class="mt-2 whitespace-pre-line text-sm"><strong>Reason:</strong> {{ $admission->damaRecord->reason }}</p>
                            <p class="mt-2 whitespace-pre-line text-sm"><strong>Risks and alternatives discussed:</strong> {{ $admission->damaRecord->risks_explained }}</p>
                            <p class="mt-2 whitespace-pre-line text-sm"><strong>Recommended next steps / return instructions:</strong> {{ $admission->damaRecord->follow_up_advice }}</p>
                            <ul class="mt-3 space-y-1 text-sm">@foreach($admission->damaRecord->witnesses as $witness)<li><a class="text-teal-700 underline" href="{{ route('admissions.dama.witness', [$admission, $witness]) }}">Witness image · {{ $witness->name }}</a></li>@endforeach</ul>
                            <a href="{{ route('admissions.dama.print', $admission) }}" target="_blank" class="mt-4 inline-flex rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white">Open / print DAMA letter</a>
                        </div>
                    @endif
                </section>
            @endif
        </aside>
    </div>
</x-app-layout>
