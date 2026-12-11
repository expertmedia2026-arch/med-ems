<?php

namespace App\Http\Controllers;

use App\Http\Requests\BookSurgeryRequest;
use App\Http\Requests\SaveEyeClinicRecordRequest;
use App\Http\Requests\UpdateSurgeryPhaseRequest;
use App\Models\SurgeryBooking;
use App\Models\Visit;
use App\Services\OphthalmologyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OphthalmologyController extends Controller
{
    public function surgeryIndex(Request $request, OphthalmologyService $ophthalmology)
    {
        return view('surgeries.index', ['bookings' => $ophthalmology->surgeryIndex($request->user())]);
    }

    public function saveEyeClinicRecord(SaveEyeClinicRecordRequest $request, Visit $visit, OphthalmologyService $ophthalmology): RedirectResponse
    {
        $ophthalmology->saveEyeClinicRecord($visit, $request->validated(), $request->user());

        return back()->with('success', 'Eye clinic examination saved.');
    }

    public function bookSurgery(BookSurgeryRequest $request, Visit $visit, OphthalmologyService $ophthalmology): RedirectResponse
    {
        $booking = $ophthalmology->bookSurgery($visit, $request->validated(), $request->user());

        return back()->with('success', "Surgery for {$booking->procedure_name} booked.");
    }

    public function updateSurgeryPhase(
        UpdateSurgeryPhaseRequest $request,
        Visit $visit,
        SurgeryBooking $surgeryBooking,
        OphthalmologyService $ophthalmology,
    ): RedirectResponse {
        abort_unless($surgeryBooking->visit_id === $visit->id, 404);
        $ophthalmology->updateSurgeryPhase($surgeryBooking, $request->validated(), $request->user());

        return back()->with('success', 'Surgery record updated.');
    }
}
