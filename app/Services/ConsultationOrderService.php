<?php

namespace App\Services;

use App\Models\DepartmentService;
use App\Models\ExternalLabRequest;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;

/**
 * Records priced department-service orders and printable referrals for tests sent outside the hospital.
 */
class ConsultationOrderService
{
    public function __construct(private readonly BillingService $billing) {}

    /** Add a priced service from the visit's department to its invoice. */
    public function orderDepartmentService(Visit $visit, int|string $serviceId, int $quantity, User $doctor): void
    {
        DB::transaction(function () use ($visit, $serviceId, $quantity, $doctor): void {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_unless($visit->isOpenFor($doctor), 403, 'This consultation is not open for editing.');

            $service = DepartmentService::query()
                ->where('department_id', $visit->department_id)
                ->where('is_active', true)
                ->findOrFail($serviceId);

            $visit->consultationServiceOrders()->create([
                'department_service_id' => $service->id,
                'requested_by' => $doctor->id,
                'service_name' => $service->name,
                'category' => $service->category,
                'quantity' => $quantity,
                'unit_price' => $service->price,
            ]);

            $this->billing->syncFor($visit);
        });
    }

    /** Remove an unpaid service order from an open consultation. */
    public function removeDepartmentService(Visit $visit, int|string $orderId, User $doctor): bool
    {
        return DB::transaction(function () use ($visit, $orderId, $doctor): bool {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_unless($visit->isOpenFor($doctor), 403, 'This consultation is not open for editing.');

            $order = $visit->consultationServiceOrders()->lockForUpdate()->findOrFail($orderId);
            if (! $this->billing->release($order)) {
                return false;
            }

            $order->delete();

            return true;
        });
    }

    /** Record a referral for tests that the hospital will send to an outside laboratory. */
    public function referToExternalLaboratory(Visit $visit, array $data, User $doctor): ExternalLabRequest
    {
        return DB::transaction(function () use ($visit, $data, $doctor): ExternalLabRequest {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            abort_unless($visit->isOpenFor($doctor), 403, 'This consultation is not open for editing.');
            abort_if($doctor->hospital?->hasModule('laboratory'), 422, 'This hospital has an in-house laboratory. Use its investigation catalogue.');

            return $visit->externalLabRequests()->create([
                'requested_by' => $doctor->id,
                'facility_name' => $data['facility_name'] ?? null,
                'investigations' => $data['investigations'],
                'clinical_notes' => $data['clinical_notes'] ?? null,
            ]);
        });
    }
}
