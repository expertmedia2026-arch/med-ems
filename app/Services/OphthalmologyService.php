<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\EyeClinicRecord;
use App\Models\SurgeryBooking;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Coordinates eye-clinic records and surgery booking through a patient's visit. */
class OphthalmologyService
{
    /** List upcoming and recent surgery bookings within the viewer's hospital scope. */
    public function surgeryIndex(User $viewer): LengthAwarePaginator
    {
        abort_unless($viewer->hasRole(Role::Admin, Role::Doctor), 403);

        return SurgeryBooking::query()
            ->with(['patient', 'surgeon', 'visit', 'admission'])
            ->when($viewer->hasRole(Role::Doctor), fn ($query) => $query->where(fn ($scope) => $scope
                ->where('surgeon_id', $viewer->id)
                ->orWhere('booked_by', $viewer->id)))
            ->orderByRaw("CASE WHEN status IN ('completed', 'cancelled') THEN 1 ELSE 0 END")
            ->orderBy('scheduled_at')
            ->paginate(20)
            ->withQueryString();
    }

    /** Save the eye examination and spectacle order for an active consultation. */
    public function saveEyeClinicRecord(Visit $visit, array $data, User $doctor): EyeClinicRecord
    {
        $this->assertOphthalmologyVisit($visit);
        abort_unless($visit->isOpenFor($doctor), 403);
        $data['glasses_prescribed'] = $data['glasses_status'] !== 'not_required';

        return EyeClinicRecord::query()->updateOrCreate(
            ['visit_id' => $visit->id],
            $data + ['recorded_by' => $doctor->id],
        );
    }

    /** Book an operation for a patient in the doctor's active consultation. */
    public function bookSurgery(Visit $visit, array $data, User $doctor): SurgeryBooking
    {
        $this->assertOphthalmologyVisit($visit);
        abort_unless($visit->isOpenFor($doctor), 403);

        return SurgeryBooking::create([
            'visit_id' => $visit->id,
            'patient_id' => $visit->patient_id,
            'surgeon_id' => $data['surgeon_id'],
            'booked_by' => $doctor->id,
            'procedure_name' => $data['procedure_name'],
            'eye' => $data['eye'] ?? null,
            'scheduled_at' => $data['scheduled_at'],
            'status' => 'booked',
        ]);
    }

    /** Record a pre-operative, operative, postoperative, or cancellation transition. */
    public function updateSurgeryPhase(SurgeryBooking $booking, array $data, User $actor): SurgeryBooking
    {
        $visit = $booking->visit()->with('department')->firstOrFail();
        $this->assertOphthalmologyVisit($visit);
        abort_unless($booking->surgeon_id === $actor->id || $booking->visit()->firstOrFail()->isOpenFor($actor), 403);

        return DB::transaction(function () use ($booking, $data, $actor): SurgeryBooking {
            $booking = SurgeryBooking::query()->lockForUpdate()->findOrFail($booking->id);
            $phase = $data['phase'];

            if ($phase === 'preoperative') {
                abort_unless($booking->status === 'booked', 422, 'Pre-operative assessment can only be recorded for a booked surgery.');
                $booking->update([
                    'status' => 'preoperative_ready',
                    'preoperative_assessment' => $data['preoperative_assessment'],
                    'preoperative_completed_by' => $actor->id,
                    'preoperative_completed_at' => now(),
                ]);
            } elseif ($phase === 'start') {
                abort_unless($booking->status === 'preoperative_ready', 422, 'Complete the pre-operative assessment before starting surgery.');
                $booking->update([
                    'status' => 'in_progress',
                    'surgery_started_by' => $actor->id,
                    'surgery_started_at' => now(),
                ]);
            } elseif ($phase === 'complete') {
                abort_unless($booking->status === 'in_progress', 422, 'Start the surgery before recording postoperative care.');
                $booking->update([
                    'status' => 'completed',
                    'operation_notes' => $data['operation_notes'],
                    'postoperative_notes' => $data['postoperative_notes'],
                    'postoperative_completed_by' => $actor->id,
                    'postoperative_completed_at' => now(),
                    'follow_up_date' => $data['follow_up_date'] ?? null,
                ]);
            } else {
                if (! in_array($booking->status, ['booked', 'preoperative_ready'], true)) {
                    throw ValidationException::withMessages(['phase' => 'A surgery can only be cancelled before it starts.']);
                }

                $booking->update([
                    'status' => 'cancelled',
                    'cancellation_reason' => $data['cancellation_reason'],
                ]);
            }

            return $booking->refresh();
        });
    }

    private function assertOphthalmologyVisit(Visit $visit): void
    {
        abort_unless($visit->department?->isOphthalmology(), 404);
    }
}
