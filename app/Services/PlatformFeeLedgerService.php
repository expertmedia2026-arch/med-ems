<?php

namespace App\Services;

use App\Models\Hospital;
use App\Models\InvoiceItem;
use App\Models\PlatformRemittance;
use App\Support\HospitalContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformFeeLedgerService
{
    private const CATEGORIES = ['platform_registration', 'monthly_platform'];

    public function __construct(private readonly HospitalContext $context) {}

    /** @return Collection<int, Hospital> */
    public function workspaceSummaries(): Collection
    {
        $hospitals = Hospital::query()->orderBy('name')->get();
        $hospitalIds = $hospitals->modelKeys();

        $earned = InvoiceItem::withoutGlobalScope('hospital')
            ->whereIn('hospital_id', $hospitalIds)
            ->whereIn('category', self::CATEGORIES)
            ->whereNotNull('payment_id')
            ->selectRaw('hospital_id, SUM(total) as platform_fees_paid_by_patients')
            ->groupBy('hospital_id')
            ->get()
            ->keyBy('hospital_id');
        $remitted = PlatformRemittance::withoutGlobalScope('hospital')
            ->whereIn('hospital_id', $hospitalIds)
            ->selectRaw('hospital_id, SUM(amount) as amount_remitted')
            ->groupBy('hospital_id')
            ->get()
            ->keyBy('hospital_id');
        $receivedOnline = InvoiceItem::withoutGlobalScope('hospital')
            ->join('payments', 'payments.id', '=', 'invoice_items.payment_id')
            ->whereIn('invoice_items.hospital_id', $hospitalIds)
            ->whereIn('invoice_items.category', self::CATEGORIES)
            ->where('payments.method', 'online')
            ->selectRaw('invoice_items.hospital_id, SUM(invoice_items.total) as platform_fees_received_online')
            ->groupBy('invoice_items.hospital_id')
            ->get()
            ->keyBy('hospital_id');

        return $hospitals->each(function (Hospital $hospital) use ($earned, $remitted, $receivedOnline): void {
            $feesPaid = (float) ($earned->get($hospital->id)?->platform_fees_paid_by_patients ?? 0);
            $amountRemitted = (float) ($remitted->get($hospital->id)?->amount_remitted ?? 0);
            $receivedDirectly = (float) ($receivedOnline->get($hospital->id)?->platform_fees_received_online ?? 0);
            $hospital->setAttribute('platform_fees_paid_by_patients', $feesPaid);
            $hospital->setAttribute('platform_fees_received_online', $receivedDirectly);
            $hospital->setAttribute('amount_remitted', $amountRemitted);
            $hospital->setAttribute('outstanding_balance', max(0, $feesPaid - $amountRemitted - $receivedDirectly));
        });
    }

    /**
     * @return array{
     *     hospital: Hospital,
     *     registration_fees: float,
     *     monthly_fees: float,
     *     platform_fees_paid_by_patients: float,
     *     platform_fees_received_online: float,
     *     amount_remitted: float,
     *     outstanding_balance: float,
     *     fee_items: Collection<int, InvoiceItem>,
     *     remittances: Collection<int, PlatformRemittance>
     * }
     */
    public function workspaceLedger(Hospital $hospital): array
    {
        $previousHospitalId = $this->context->id();
        $this->context->set((int) $hospital->id);

        try {
            $feeItems = InvoiceItem::withoutGlobalScope('hospital')
                ->with(['invoice.patient', 'payment'])
                ->where('hospital_id', $hospital->id)
                ->whereIn('category', self::CATEGORIES)
                ->whereNotNull('payment_id')
                ->latest('created_at')
                ->get();
            $remittances = PlatformRemittance::withoutGlobalScope('hospital')
                ->with('recorder')
                ->where('hospital_id', $hospital->id)
                ->latest('remitted_at')
                ->latest('id')
                ->get();
        } finally {
            $this->context->set($previousHospitalId);
        }
        $registrationFees = (float) $feeItems->where('category', 'platform_registration')->sum('total');
        $monthlyFees = (float) $feeItems->where('category', 'monthly_platform')->sum('total');
        $totalPaidByPatients = $registrationFees + $monthlyFees;
        $amountRemitted = (float) $remittances->sum('amount');
        $receivedOnline = (float) $feeItems->filter(fn (InvoiceItem $item): bool => $item->payment?->method === 'online')->sum('total');

        return [
            'hospital' => $hospital,
            'registration_fees' => $registrationFees,
            'monthly_fees' => $monthlyFees,
            'platform_fees_paid_by_patients' => $totalPaidByPatients,
            'platform_fees_received_online' => $receivedOnline,
            'amount_remitted' => $amountRemitted,
            'outstanding_balance' => max(0, $totalPaidByPatients - $amountRemitted - $receivedOnline),
            'fee_items' => $feeItems,
            'remittances' => $remittances,
        ];
    }

    /** @param array{amount: numeric, remitted_at: string, reference?: string|null, note?: string|null} $data */
    public function recordRemittance(Hospital $hospital, array $data, int $recordedBy): PlatformRemittance
    {
        return DB::transaction(function () use ($hospital, $data, $recordedBy): PlatformRemittance {
            $hospital = Hospital::query()->lockForUpdate()->findOrFail($hospital->id);
            $feesPaid = (float) InvoiceItem::withoutGlobalScope('hospital')
                ->where('hospital_id', $hospital->id)
                ->whereIn('category', self::CATEGORIES)
                ->whereNotNull('payment_id')
                ->sum('total');
            $receivedOnline = (float) InvoiceItem::withoutGlobalScope('hospital')
                ->join('payments', 'payments.id', '=', 'invoice_items.payment_id')
                ->where('invoice_items.hospital_id', $hospital->id)
                ->whereIn('invoice_items.category', self::CATEGORIES)
                ->where('payments.method', 'online')
                ->sum('invoice_items.total');
            $amountRemitted = (float) PlatformRemittance::withoutGlobalScope('hospital')
                ->where('hospital_id', $hospital->id)
                ->sum('amount');
            $outstanding = max(0, $feesPaid - $amountRemitted - $receivedOnline);

            if ((float) $data['amount'] > $outstanding) {
                throw ValidationException::withMessages([
                    'amount' => 'The remittance cannot be more than the current outstanding balance of ₦'.number_format($outstanding, 2).'.',
                ]);
            }

            $previousHospitalId = $this->context->id();
            $this->context->set((int) $hospital->id);

            try {
                return PlatformRemittance::create([
                    'hospital_id' => $hospital->id,
                    'recorded_by' => $recordedBy,
                    'amount' => $data['amount'],
                    'remitted_at' => $data['remitted_at'],
                    'reference' => $data['reference'] ?? null,
                    'note' => $data['note'] ?? null,
                ]);
            } finally {
                $this->context->set($previousHospitalId);
            }
        });
    }
}
