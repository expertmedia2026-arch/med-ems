<x-app-layout>
    <x-slot name="header">Surgery bookings</x-slot>

    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-xl font-semibold text-slate-900">Surgery schedule</h2>
            <p class="mt-1 text-sm text-slate-600">Your bookings, admission links, and perioperative status.</p>
        </div>
        <a href="{{ route('consultations.index') }}" class="rounded-lg border border-teal-700 px-4 py-2 text-sm font-medium text-teal-800 hover:bg-teal-50">Back to consultations</a>
    </div>

    <div class="overflow-hidden rounded-xl border bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr><th class="px-5 py-3">Date and procedure</th><th class="px-5 py-3">Patient</th><th class="px-5 py-3">Eye</th><th class="px-5 py-3">Status</th><th class="px-5 py-3">Admission</th><th class="px-5 py-3"></th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($bookings as $booking)
                        <tr>
                            <td class="px-5 py-4"><p class="font-semibold text-slate-900">{{ $booking->procedure_name }}</p><p class="mt-1 text-xs text-slate-500">{{ $booking->scheduled_at->format('D, d M Y · g:i A') }}</p></td>
                            <td class="px-5 py-4"><p class="font-medium">{{ $booking->patient->full_name }}</p><p class="text-xs text-slate-500">{{ $booking->patient->hospital_number }}</p></td>
                            <td class="px-5 py-4">{{ $booking->eye ? ucfirst($booking->eye) : '—' }}</td>
                            <td class="px-5 py-4"><x-badge :color="$booking->status === 'completed' ? 'green' : ($booking->status === 'cancelled' ? 'red' : 'amber')">{{ str_replace('_', ' ', ucfirst($booking->status)) }}</x-badge></td>
                            <td class="px-5 py-4">{{ $booking->admission?->admission_number ?? 'Not admitted' }}</td>
                            <td class="px-5 py-4 text-right">
                                @if ($booking->admission)
                                    <a href="{{ route('admissions.show', $booking->admission) }}" class="font-medium text-teal-700 hover:underline">Open admission</a>
                                @else
                                    <a href="{{ route('consultations.show', $booking->visit) }}" class="font-medium text-teal-700 hover:underline">Open consultation</a>
                                @endif
                            </td>
                        </tr>
                        <tr class="bg-slate-50/70">
                            <td colspan="6" class="px-5 pb-4 text-sm">
                                <div class="flex flex-wrap gap-x-5 gap-y-2 text-slate-600">
                                    @if ($booking->preoperative_assessment)<span><strong>Pre-op:</strong> {{ $booking->preoperative_assessment }}</span>@endif
                                    @if ($booking->operation_notes)<span><strong>Operation:</strong> {{ $booking->operation_notes }}</span>@endif
                                    @if ($booking->postoperative_notes)<span><strong>Post-op:</strong> {{ $booking->postoperative_notes }}</span>@endif
                                    @if ($booking->cancellation_reason)<span class="text-red-700"><strong>Cancelled:</strong> {{ $booking->cancellation_reason }}</span>@endif
                                </div>
                                @if (auth()->id() === $booking->surgeon_id && in_array($booking->status, ['booked', 'preoperative_ready', 'in_progress'], true))
                                    <form method="POST" action="{{ route('consultations.surgeries.update', [$booking->visit, $booking]) }}" class="mt-3 grid gap-3 sm:grid-cols-2">
                                        @csrf @method('PATCH')
                                        @if ($booking->status === 'booked')
                                            <input type="hidden" name="phase" value="preoperative">
                                            <label class="sm:col-span-2">Pre-operative assessment<textarea name="preoperative_assessment" required rows="2" class="mt-1 block w-full rounded-lg border-slate-300 text-sm"></textarea></label>
                                            <div class="flex flex-wrap justify-end gap-3 sm:col-span-2"><button class="text-sm font-semibold text-teal-800">Complete pre-op assessment</button></div>
                                        @elseif ($booking->status === 'preoperative_ready')
                                            <input type="hidden" name="phase" value="start"><p class="self-center">Pre-op is complete.</p><div class="flex justify-end"><button class="rounded-lg bg-amber-600 px-3 py-2 text-sm font-semibold text-white">Start surgery</button></div>
                                        @elseif ($booking->status === 'in_progress')
                                            <input type="hidden" name="phase" value="complete">
                                            <label>Operation notes<textarea name="operation_notes" required rows="2" class="mt-1 block w-full rounded-lg border-slate-300 text-sm"></textarea></label>
                                            <label>Post-operative care<textarea name="postoperative_notes" required rows="2" class="mt-1 block w-full rounded-lg border-slate-300 text-sm"></textarea></label>
                                            <label>Follow-up date<input type="date" name="follow_up_date" class="mt-1 block w-full rounded-lg border-slate-300 text-sm"></label>
                                            <div class="flex items-end justify-end"><button class="rounded-lg bg-teal-700 px-3 py-2 text-sm font-semibold text-white">Complete surgery</button></div>
                                        @endif
                                    </form>
                                    @if (in_array($booking->status, ['booked', 'preoperative_ready'], true))
                                        <form method="POST" action="{{ route('consultations.surgeries.update', [$booking->visit, $booking]) }}" class="mt-2 flex flex-wrap gap-2">
                                            @csrf @method('PATCH')<input type="hidden" name="phase" value="cancel">
                                            <input name="cancellation_reason" required maxlength="1000" placeholder="Reason to cancel" class="rounded-lg border-slate-300 text-sm">
                                            <button class="text-sm font-medium text-red-700 hover:underline">Cancel booking</button>
                                        </form>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-5 py-12 text-center text-slate-500">No surgery bookings yet. Book a procedure from an active consultation.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t px-5 py-4">{{ $bookings->links() }}</div>
    </div>
</x-app-layout>
