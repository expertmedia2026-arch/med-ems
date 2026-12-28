<?php

namespace App\Services;

use App\Models\HospitalPaymentAccount;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\OnlinePayment;
use App\Models\User;
use App\Notifications\HospitalActionNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Coordinates Paystack payment attempts with invoice items and reserved drug stock.
 *
 * Gateway verification happens before local settlement; successful settlement is
 * serialized in a database transaction so callbacks and webhooks cannot apply an
 * invoice item twice.
 */
class OnlinePaymentService
{
    /**
     * @param  PaystackGateway  $gateway  Gateway client used to initialize and verify payments.
     * @param  DrugInventoryService  $inventory  Inventory operations used to preserve dispensed stock.
     */
    public function __construct(
        private PaystackGateway $gateway,
        private DrugInventoryService $inventory,
    ) {}

    /**
     * Find a payment attempt only when it belongs to the requesting patient.
     *
     * @param  string  $reference  Gateway/payment reference supplied by the caller.
     * @param  int  $patientId  Patient identity used to constrain the lookup.
     * @return OnlinePayment|null The matching attempt, or null when it is absent or belongs to someone else.
     */
    public function findForPatient(string $reference, int $patientId): ?OnlinePayment
    {
        return OnlinePayment::where('reference', $reference)
            ->where('patient_id', $patientId)
            ->first();
    }

    /**
     * Record a pending attempt and ask the gateway for a hosted checkout URL.
     *
     * The attempt is stored with its invoice, patient, amount, and item IDs before
     * contacting the gateway. If initialization fails, the attempt is marked failed
     * and the exception is rethrown for the caller to handle.
     *
     * @param  Invoice  $invoice  Invoice whose selected items are being paid.
     * @param  Collection<int, InvoiceItem>  $items  Unpaid invoice items included in this attempt.
     * @param  User  $user  Account whose email is sent to the payment gateway.
     * @return string The Paystack hosted checkout URL.
     */
    public function start(Invoice $invoice, Collection $items, User $user): string
    {
        $amount = round((float) $items->sum('total'), 2);
        $platformFee = round((float) $items->whereIn('category', ['platform_registration', 'monthly_platform'])->sum('total'), 2);
        $paymentAccount = HospitalPaymentAccount::query()
            ->where('hospital_id', $invoice->hospital_id)
            ->where('status', 'active')
            ->first();

        if (! $paymentAccount || blank($paymentAccount->paystack_subaccount_code)) {
            throw new \RuntimeException('This hospital has not linked a verified Paystack settlement account.');
        }

        $attempt = OnlinePayment::create([
            'patient_id' => $invoice->patient_id,
            'invoice_id' => $invoice->id,
            'reference' => 'HMS'.now()->format('ymdHis').strtoupper(Str::random(6)),
            'amount' => $amount,
            'platform_fee_amount' => $platformFee,
            'subaccount_code' => $paymentAccount->paystack_subaccount_code,
            'item_ids' => $items->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ]);

        try {
            return $this->gateway->initialize(
                email: $user->email,
                amountKobo: (int) round($amount * 100),
                reference: $attempt->reference,
                callbackUrl: route('portal.payments.callback'),
                metadata: ['online_payment_id' => $attempt->id, 'invoice' => $invoice->invoice_number],
                subaccountCode: $paymentAccount->paystack_subaccount_code,
                transactionChargeKobo: (int) round($platformFee * 100),
            );
        } catch (\Throwable $e) {
            $attempt->update(['status' => 'failed', 'note' => 'Could not reach the payment gateway.']);

            throw $e;
        }
    }

    /**
     * Verify a gateway reference and apply a confirmed payment to its invoice items.
     *
     * Repeated callback, webhook, or retry calls are safe: terminal attempts are
     * returned without re-settlement, while row locks and a transaction protect
     * payment and invoice-item updates. A successful gateway payment with a currency,
     * amount, item, or stock discrepancy is marked for manual review and billing staff
     * are notified instead of being applied automatically.
     *
     * @param  string  $reference  Payment reference to verify with the gateway.
     * @return OnlinePayment|null The updated attempt, or null when no local attempt exists.
     */
    public function confirm(string $reference): ?OnlinePayment
    {
        $attempt = OnlinePayment::where('reference', $reference)->first();

        if (! $attempt) {
            return null;
        }

        if (in_array($attempt->status, ['success', 'review'], true)) {
            return $attempt;
        }

        $result = $this->gateway->verify($reference);

        if ($result['status'] !== 'success') {
            // Still in progress: leave it pending. Anything else means it did not go through.
            if (! in_array($result['status'], ['ongoing', 'pending', 'processing', 'queued'], true)) {
                $attempt->update(['status' => 'failed', 'note' => 'Gateway status: '.$result['status']]);
            }

            return $attempt->fresh();
        }

        // Paid, but is it the amount we asked for?
        $expected = (int) round((float) $attempt->amount * 100);

        if ($result['requested_amount_kobo'] !== $expected || $result['currency'] !== 'NGN') {
            $attempt->update([
                'status' => 'review',
                'paid_at' => now(),
                'note' => 'Amount or currency did not match what was requested. Check the gateway dashboard.',
            ]);
            $this->notifyPaymentReview($attempt);

            return $attempt->fresh();
        }

        return DB::transaction(function () use ($attempt) {
            $attempt = OnlinePayment::lockForUpdate()->find($attempt->id);

            if (in_array($attempt->status, ['success', 'review'], true)) {
                return $attempt; // the webhook or the callback got here first
            }

            $invoice = Invoice::lockForUpdate()->find($attempt->invoice_id);

            $items = $invoice->items()
                ->whereIn('id', $attempt->item_ids)
                ->whereNull('payment_id')
                ->where('total', '>', 0)
                ->lockForUpdate()
                ->get();

            // Something was settled at the billing desk in the meantime: do not record twice
            if ($items->count() !== count($attempt->item_ids)) {
                $attempt->update([
                    'status' => 'review',
                    'paid_at' => now(),
                    'note' => 'Paid online, but some items were already settled at the billing desk. Refund or reconcile in the gateway dashboard.',
                ]);
                $this->notifyPaymentReview($attempt);

                return $attempt;
            }

            if (! $this->inventory->ensureItemsReserved($items, null)) {
                $attempt->update([
                    'status' => 'review',
                    'paid_at' => now(),
                    'note' => 'Payment succeeded online, but the reserved drug stock could not be reacquired. Refund or reconcile in the gateway dashboard.',
                ]);
                $this->notifyPaymentReview($attempt);

                return $attempt;
            }

            $payment = $invoice->payments()->create([
                'amount' => $attempt->amount,
                'method' => 'online',
                'reference' => $attempt->reference,
                'received_by' => null,
            ]);

            InvoiceItem::whereIn('id', $items->pluck('id'))->update(['payment_id' => $payment->id]);

            // Paying the registration fee activates the portal login
            if ($items->contains('category', 'registration')) {
                $invoice->patient()->whereNull('registration_paid_at')->update(['registration_paid_at' => now()]);
            }

            $attempt->update([
                'status' => 'success',
                'paid_at' => now(),
                'payment_id' => $payment->id,
                'note' => null,
            ]);

            $attempt->loadMissing('patient.user');
            $patientUser = $attempt->patient?->user;
            if ($patientUser && $patientUser->hospital?->hasModule('patient_portal')) {
                $patientUser->notify(new HospitalActionNotification(
                    'Online payment confirmed',
                    'Your online payment of ₦'.number_format((float) $attempt->amount, 2).' has been confirmed.',
                    route('portal.invoices.show', $invoice),
                    'receipt',
                ));
            }

            $visit = $items->contains('category', 'consultation')
                ? $invoice->loadMissing('visit.patient')->visit
                : null;
            if ($visit) {
                app(WorkflowNotificationService::class)->nursesFor(
                    $visit,
                    'Patient ready for triage',
                    "{$visit->patient->full_name} ({$visit->patient->hospital_number}) has paid the consultation charge and is ready for vitals.",
                );
            }

            return $attempt;
        });
    }

    /**
     * Recheck recent pending invoice attempts in case the patient left checkout early.
     *
     * Gateway errors are reported and do not stop the remaining attempts from being
     * refreshed. Only pending attempts created within the previous day are checked.
     *
     * @param  Invoice  $invoice  Invoice whose recent attempts should be refreshed.
     */
    public function refreshPending(Invoice $invoice): void
    {
        OnlinePayment::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->where('created_at', '>=', now()->subDay())
            ->get()
            ->each(function (OnlinePayment $attempt) {
                try {
                    $this->confirm($attempt->reference);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }

    /**
     * Alert hospital billing staff when a verified payment needs manual reconciliation.
     *
     * The hospital is taken from the attempt's patient; no notification is sent when
     * that relationship cannot provide a valid hospital ID.
     *
     * @param  OnlinePayment  $attempt  Gateway payment requiring review.
     */
    private function notifyPaymentReview(OnlinePayment $attempt): void
    {
        $attempt->loadMissing('patient');
        $hospitalId = (int) $attempt->patient?->hospital_id;
        if ($hospitalId <= 0) {
            return;
        }

        app(WorkflowNotificationService::class)->billing(
            $hospitalId,
            'Online payment needs review',
            'An online payment could not be applied automatically. Review the payment in Billing.',
        );
    }

    /**
     * Determine whether a recent pending attempt already covers any selected item.
     *
     * This guards checkout against overlapping attempts for the same invoice items.
     *
     * @param  Invoice  $invoice  Invoice containing the items.
     * @param  Collection<int, InvoiceItem>  $items  Items proposed for a new attempt.
     * @return bool True when an attempt created in the last 15 minutes overlaps.
     */
    public function hasPendingOverlap(Invoice $invoice, Collection $items): bool
    {
        $ids = $items->pluck('id')->map(fn ($id) => (int) $id)->all();

        return OnlinePayment::where('invoice_id', $invoice->id)
            ->where('status', 'pending')
            ->where('created_at', '>=', now()->subMinutes(15))
            ->get()
            ->contains(fn (OnlinePayment $attempt) => count(array_intersect($attempt->item_ids, $ids)) > 0);
    }
}
