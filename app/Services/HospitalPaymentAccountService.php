<?php

namespace App\Services;

use App\Models\Hospital;
use App\Models\HospitalPaymentAccount;
use App\Models\HospitalSetting;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class HospitalPaymentAccountService
{
    public function __construct(private readonly PaystackGateway $gateway) {}

    /** @return array{account_name: string, account_number: string} */
    public function resolve(string $accountNumber, string $bankCode): array
    {
        return $this->gateway->resolveAccountNumber($accountNumber, $bankCode);
    }

    public function save(
        Hospital $hospital,
        User $submitter,
        string $bankCode,
        string $bankName,
        string $accountNumber,
        string $confirmedAccountName,
    ): HospitalPaymentAccount {
        $resolved = $this->gateway->resolveAccountNumber($accountNumber, $bankCode);

        if (mb_strtolower(trim($confirmedAccountName)) !== mb_strtolower(trim($resolved['account_name']))) {
            throw ValidationException::withMessages([
                'confirmed_account_name' => 'The confirmed account name does not match the bank account Paystack resolved. Please verify the account name before saving.',
            ]);
        }

        $settings = HospitalSetting::withoutGlobalScope('hospital')
            ->where('hospital_id', $hospital->id)
            ->first();
        $details = [
            'business_name' => $hospital->name,
            'settlement_bank' => $bankCode,
            'account_number' => $accountNumber,
            'percentage_charge' => 0,
            'description' => 'Hospital workspace settlement account',
            'primary_contact_email' => $settings?->email ?: $submitter->email,
            'primary_contact_name' => $submitter->name,
            'primary_contact_phone' => $settings?->phone ?: null,
            'active' => true,
            'settlement_schedule' => 'auto',
        ];
        $paymentAccount = HospitalPaymentAccount::query()->where('hospital_id', $hospital->id)->first();
        $subaccount = $paymentAccount?->paystack_subaccount_code
            ? $this->gateway->updateSubaccount($paymentAccount->paystack_subaccount_code, $details)
            : $this->gateway->createSubaccount($details);

        return HospitalPaymentAccount::query()->updateOrCreate(
            ['hospital_id' => $hospital->id],
            [
                'submitted_by' => $submitter->id,
                'settlement_bank_code' => $bankCode,
                'settlement_bank_name' => $bankName,
                'settlement_account_number' => $accountNumber,
                'settlement_account_name' => $resolved['account_name'],
                'paystack_subaccount_code' => $subaccount['subaccount_code'],
                'status' => 'active',
                'verified_at' => now(),
            ],
        );
    }
}
