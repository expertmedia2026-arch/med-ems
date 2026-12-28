<details class="mb-6 rounded-xl border bg-white shadow-sm">
    <summary class="flex cursor-pointer list-none items-center justify-between gap-4 px-5 py-4 marker:hidden">
        <span>
            <span class="block font-semibold text-slate-900">Eye clinic and surgery</span>
            <span class="mt-1 block text-sm text-slate-500">Eye examination, glasses, surgery bookings, and perioperative care</span>
        </span>
        <span class="shrink-0 rounded-full border border-slate-200 px-3 py-1 text-xs font-medium text-slate-600">Optional details</span>
    </summary>
    <div class="space-y-6 p-5">
        @if ($editable)
            <form method="POST" action="{{ route('consultations.eye-clinic.update', $visit) }}" class="grid gap-4 sm:grid-cols-2">
                @csrf @method('PUT')
                <label class="{{ $label }} sm:col-span-2">Presenting eye complaint<textarea name="presenting_complaint" rows="2" class="{{ $input }}">{{ old('presenting_complaint', $visit->eyeClinicRecord?->presenting_complaint) }}</textarea></label>
                <label class="{{ $label }}">Visual acuity · right<input name="visual_acuity_right" value="{{ old('visual_acuity_right', $visit->eyeClinicRecord?->visual_acuity_right) }}" placeholder="e.g. 6/6" class="{{ $input }}"></label>
                <label class="{{ $label }}">Visual acuity · left<input name="visual_acuity_left" value="{{ old('visual_acuity_left', $visit->eyeClinicRecord?->visual_acuity_left) }}" placeholder="e.g. 6/9" class="{{ $input }}"></label>
                <label class="{{ $label }}">Eye pressure · right<input name="intraocular_pressure_right" value="{{ old('intraocular_pressure_right', $visit->eyeClinicRecord?->intraocular_pressure_right) }}" class="{{ $input }}"></label>
                <label class="{{ $label }}">Eye pressure · left<input name="intraocular_pressure_left" value="{{ old('intraocular_pressure_left', $visit->eyeClinicRecord?->intraocular_pressure_left) }}" class="{{ $input }}"></label>
                <label class="{{ $label }} sm:col-span-2">Eye diagnosis<textarea name="diagnosis" rows="2" class="{{ $input }}">{{ old('diagnosis', $visit->eyeClinicRecord?->diagnosis) }}</textarea></label>
                <label class="{{ $label }} sm:col-span-2">Examination and treatment notes<textarea name="clinical_notes" rows="3" class="{{ $input }}">{{ old('clinical_notes', $visit->eyeClinicRecord?->clinical_notes) }}</textarea></label>
                <div class="sm:col-span-2 rounded-lg border border-slate-200 p-4">
                    <h4 class="font-medium">Glasses / spectacle order</h4>
                    <div class="mt-3 grid gap-3 sm:grid-cols-3">
                        @foreach ([['right_sphere','Right sphere'], ['right_cylinder','Right cylinder'], ['right_axis','Right axis'], ['left_sphere','Left sphere'], ['left_cylinder','Left cylinder'], ['left_axis','Left axis'], ['near_addition','Near addition']] as [$field, $title])
                            <label class="{{ $label }}">{{ $title }}<input name="{{ $field }}" value="{{ old($field, $visit->eyeClinicRecord?->{$field}) }}" class="{{ $input }}"></label>
                        @endforeach
                        <label class="{{ $label }}">Collection status<select name="glasses_status" required class="{{ $input }}">
                            @foreach (['not_required' => 'Not required', 'prescribed' => 'Prescribed', 'ready' => 'Ready for collection', 'collected' => 'Collected'] as $status => $title)
                                <option value="{{ $status }}" @selected(old('glasses_status', $visit->eyeClinicRecord?->glasses_status ?? 'not_required') === $status)>{{ $title }}</option>
                            @endforeach
                        </select></label>
                        <label class="{{ $label }}">Collection date<input type="date" name="glasses_collected_at" value="{{ old('glasses_collected_at', $visit->eyeClinicRecord?->glasses_collected_at?->format('Y-m-d')) }}" class="{{ $input }}"></label>
                        <label class="{{ $label }} sm:col-span-3">Optical shop notes<textarea name="glasses_notes" rows="2" class="{{ $input }}">{{ old('glasses_notes', $visit->eyeClinicRecord?->glasses_notes) }}</textarea></label>
                    </div>
                </div>
                <div class="sm:col-span-2 flex justify-end"><button class="rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white">Save eye clinic record</button></div>
            </form>

            <form method="POST" action="{{ route('consultations.surgeries.store', $visit) }}" class="grid gap-4 border-t pt-5 sm:grid-cols-2">
                @csrf
                <h4 class="font-semibold sm:col-span-2">Book surgery</h4>
                <label class="{{ $label }}">Procedure<input name="procedure_name" required maxlength="200" value="{{ old('procedure_name') }}" placeholder="e.g. cataract extraction" class="{{ $input }}"></label>
                <label class="{{ $label }}">Eye<select name="eye" class="{{ $input }}"><option value="">Not specified</option><option value="right">Right</option><option value="left">Left</option><option value="both">Both</option></select></label>
                <label class="{{ $label }}">Date and time<input type="datetime-local" name="scheduled_at" required value="{{ old('scheduled_at') }}" class="{{ $input }}"></label>
                <label class="{{ $label }}">Surgeon<select name="surgeon_id" required class="{{ $input }}"><option value="">Select surgeon</option>@foreach ($surgeons as $surgeon)<option value="{{ $surgeon->id }}" @selected(old('surgeon_id', auth()->id()) == $surgeon->id)>{{ $surgeon->name }}</option>@endforeach</select></label>
                <div class="sm:col-span-2 flex justify-end"><button class="rounded-lg border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-800">Book surgery</button></div>
            </form>
        @elseif ($visit->eyeClinicRecord)
            <div class="grid gap-3 text-sm sm:grid-cols-2">
                <p><strong>Eye diagnosis:</strong> {{ $visit->eyeClinicRecord->diagnosis ?: '—' }}</p>
                <p><strong>Visual acuity:</strong> Right {{ $visit->eyeClinicRecord->visual_acuity_right ?: '—' }} · Left {{ $visit->eyeClinicRecord->visual_acuity_left ?: '—' }}</p>
                <p class="sm:col-span-2"><strong>Eye notes:</strong> {{ $visit->eyeClinicRecord->clinical_notes ?: '—' }}</p>
                <p><strong>Glasses:</strong> {{ str_replace('_', ' ', ucfirst($visit->eyeClinicRecord->glasses_status)) }}</p>
                <p><strong>Prescription:</strong> R {{ $visit->eyeClinicRecord->right_sphere ?: '—' }} / {{ $visit->eyeClinicRecord->right_cylinder ?: '—' }} × {{ $visit->eyeClinicRecord->right_axis ?: '—' }} · L {{ $visit->eyeClinicRecord->left_sphere ?: '—' }} / {{ $visit->eyeClinicRecord->left_cylinder ?: '—' }} × {{ $visit->eyeClinicRecord->left_axis ?: '—' }}</p>
            </div>
        @endif

        @if ($visit->surgeryBookings->isNotEmpty())
            <div class="space-y-4 border-t pt-5">
                <h4 class="font-semibold">Surgery bookings and care</h4>
                @foreach ($visit->surgeryBookings as $booking)
                    <article class="rounded-lg border p-4">
                        <div class="flex flex-wrap justify-between gap-2">
                            <div><p class="font-medium">{{ $booking->procedure_name }}{{ $booking->eye ? ' · '.ucfirst($booking->eye).' eye' : '' }}</p><p class="text-sm text-slate-500">{{ $booking->scheduled_at->format('d M Y, g:i A') }} · {{ $booking->surgeon->name }}</p>@if ($booking->admission_id)<p class="text-xs text-teal-700">Linked admission {{ $booking->admission_id }}</p>@endif</div>
                            <x-badge :color="$booking->status === 'completed' ? 'green' : ($booking->status === 'cancelled' ? 'red' : 'amber')">{{ str_replace('_', ' ', ucfirst($booking->status)) }}</x-badge>
                        </div>
                        @if ($booking->preoperative_assessment)<p class="mt-3 text-sm"><strong>Pre-operative assessment:</strong> {{ $booking->preoperative_assessment }}</p>@endif
                        @if ($booking->operation_notes)<p class="mt-2 text-sm"><strong>Operation:</strong> {{ $booking->operation_notes }}</p>@endif
                        @if ($booking->postoperative_notes)<p class="mt-2 text-sm"><strong>Postoperative care:</strong> {{ $booking->postoperative_notes }}</p>@endif
                        @if ($booking->surgery_started_at)<p class="mt-2 text-sm"><strong>Started:</strong> {{ $booking->surgery_started_at->format('d M Y, g:i A') }}{{ $booking->surgeryStarter?->name ? ' by '.$booking->surgeryStarter->name : '' }}</p>@endif
                        @if ($booking->cancellation_reason)<p class="mt-2 text-sm text-red-700"><strong>Cancellation reason:</strong> {{ $booking->cancellation_reason }}</p>@endif
                        @if ($booking->follow_up_date)<p class="mt-2 text-sm"><strong>Follow-up:</strong> {{ $booking->follow_up_date->format('d M Y') }}</p>@endif
                        @if ($editable && $booking->surgeon_id === auth()->id())
                            <form method="POST" action="{{ route('consultations.surgeries.update', [$visit, $booking]) }}" class="mt-4 grid gap-3 border-t pt-4 sm:grid-cols-2">
                                @csrf @method('PATCH')
                                @if ($booking->status === 'booked')
                                    <input type="hidden" name="phase" value="preoperative">
                                    <label class="{{ $label }} sm:col-span-2">Pre-operative assessment<textarea name="preoperative_assessment" required rows="2" class="{{ $input }}"></textarea></label>
                                    <div class="sm:col-span-2 flex justify-end"><button class="rounded-lg border px-3 py-2 text-sm">Complete pre-op assessment</button></div>
                                @elseif ($booking->status === 'preoperative_ready')
                                    <input type="hidden" name="phase" value="start"><p class="self-center text-sm">Pre-op is complete. Start the procedure when ready.</p><div class="flex justify-end"><button class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Start surgery</button></div>
                                @elseif ($booking->status === 'in_progress')
                                    <input type="hidden" name="phase" value="complete">
                                    <label class="{{ $label }}">Operation notes<textarea name="operation_notes" required rows="2" class="{{ $input }}"></textarea></label>
                                    <label class="{{ $label }}">Post-operative care<textarea name="postoperative_notes" required rows="2" class="{{ $input }}"></textarea></label>
                                    <label class="{{ $label }}">Follow-up date<input type="date" name="follow_up_date" class="{{ $input }}"></label>
                                    <div class="flex items-end justify-end"><button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Complete surgery and record post-op</button></div>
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
        @endif
    </div>
</details>
