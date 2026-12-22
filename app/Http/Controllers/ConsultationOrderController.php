<?php

namespace App\Http\Controllers;

use App\Models\ConsultationServiceOrder;
use App\Models\ExternalLabRequest;
use App\Models\Visit;
use App\Services\ConsultationOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ConsultationOrderController extends Controller
{
    public function storeDepartmentService(Request $request, Visit $visit, ConsultationOrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'department_service_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $orders->orderDepartmentService(
            $visit,
            (int) $data['department_service_id'],
            (int) $data['quantity'],
            $request->user(),
        );

        return back()->with('success', 'Department service added to the visit and billing invoice.');
    }

    public function destroyDepartmentService(
        Request $request,
        Visit $visit,
        ConsultationServiceOrder $consultationServiceOrder,
        ConsultationOrderService $orders,
    ): RedirectResponse {
        if (! $orders->removeDepartmentService($visit, $consultationServiceOrder->id, $request->user())) {
            return back()->with('error', 'This service has already been paid for and cannot be removed.');
        }

        return back()->with('success', 'Department service removed from the visit.');
    }

    public function storeExternalLabRequest(Request $request, Visit $visit, ConsultationOrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'facility_name' => ['nullable', 'string', 'max:200'],
            'investigations' => ['required', 'string', 'max:5000'],
            'clinical_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $orders->referToExternalLaboratory($visit, $data, $request->user());

        return back()->with('success', 'External laboratory referral recorded. Print it for the patient to take to the selected facility.');
    }

    public function printExternalLabRequest(
        Request $request,
        Visit $visit,
        ExternalLabRequest $externalLabRequest,
    ): View {
        abort_unless($visit->doctor_id === $request->user()->id, 403);
        $visit->load(['patient', 'doctor', 'department']);
        $externalLabRequest->load('requester');

        return view('consultations.external-lab-referral', compact('visit', 'externalLabRequest'));
    }
}
