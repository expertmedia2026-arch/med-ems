<?php

namespace App\Http\Controllers;

use App\Services\HospitalPaymentAccountService;
use App\Services\PaystackGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HospitalPaymentAccountController extends Controller
{
    public function banks(PaystackGateway $gateway): JsonResponse
    {
        try {
            return response()->json(['banks' => $gateway->banks()]);
        } catch (\RuntimeException) {
            return response()->json([
                'message' => 'The platform Paystack account is not ready to load banks. Contact the platform administrator.',
            ], 503);
        }
    }

    public function resolve(Request $request, HospitalPaymentAccountService $accounts): JsonResponse
    {
        $data = $request->validate([
            'settlement_bank_code' => ['required', 'string', 'max:32'],
            'settlement_account_number' => ['required', 'digits:10'],
        ]);

        try {
            return response()->json($accounts->resolve(
                $data['settlement_account_number'],
                $data['settlement_bank_code'],
            ));
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'settlement_account_number' => $exception->getMessage(),
            ]);
        }
    }

    public function store(Request $request, HospitalPaymentAccountService $accounts): RedirectResponse
    {
        $data = $request->validate([
            'settlement_bank_code' => ['required', 'string', 'max:32'],
            'settlement_bank_name' => ['required', 'string', 'max:150'],
            'settlement_account_number' => ['required', 'digits:10'],
            'confirmed_account_name' => ['required', 'string', 'max:255'],
        ]);

        try {
            $paymentAccount = $accounts->save(
                $request->user()->hospital,
                $request->user(),
                $data['settlement_bank_code'],
                $data['settlement_bank_name'],
                $data['settlement_account_number'],
                $data['confirmed_account_name'],
            );
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages([
                'settlement_account_number' => $exception->getMessage(),
            ]);
        }

        return redirect()->route('settings.payment-account')
            ->with('success', $paymentAccount->status === 'active'
                ? 'Your settlement account was verified and linked for Paystack payouts.'
                : 'The account details were saved. Paystack subaccount verification is pending, so online checkout remains disabled.');
    }
}
