<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Makes authenticated Paystack API requests using the platform account. */
class PaystackGateway
{
    /**
     * Initialize a Paystack transaction and return the hosted checkout URL.
     *
     * Amounts are submitted in kobo and the transaction currency is NGN. A failed
     * HTTP response or unsuccessful Paystack response raises RuntimeException.
     *
     * @param  string  $email  Payer email sent to Paystack.
     * @param  int  $amountKobo  Transaction amount in the gateway's minor currency unit.
     * @param  string  $reference  Unique local payment reference.
     * @param  string  $callbackUrl  URL Paystack should return the payer to.
     * @param  array<string, mixed>  $metadata  Optional transaction metadata.
     * @param  string|null  $subaccountCode  Hospital subaccount that receives the hospital share.
     * @param  int|null  $transactionChargeKobo  Fixed platform share in kobo.
     * @return string Hosted Paystack authorization URL.
     */
    public function initialize(
        string $email,
        int $amountKobo,
        string $reference,
        string $callbackUrl,
        array $metadata = [],
        ?string $subaccountCode = null,
        ?int $transactionChargeKobo = null,
    ): string {
        $payload = [
            'email' => $email,
            'amount' => $amountKobo,
            'currency' => 'NGN',
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => $metadata,
        ];

        if (filled($subaccountCode)) {
            $payload['subaccount'] = $subaccountCode;
        }

        if ($transactionChargeKobo !== null && $transactionChargeKobo > 0) {
            $payload['transaction_charge'] = $transactionChargeKobo;
        }

        $response = $this->http()->post('/transaction/initialize', $payload);

        if (! $response->successful() || ! $response->json('status')) {
            throw new RuntimeException('Paystack initialize failed: '.$response->body());
        }

        return $response->json('data.authorization_url');
    }

    /** @return array<int, array{name: string, code: string}> */
    public function banks(): array
    {
        $response = $this->http()->get('/bank', ['country' => 'nigeria', 'perPage' => 100]);

        if (! $response->successful() || ! $response->json('status')) {
            throw new RuntimeException('Paystack could not load bank details.');
        }

        return collect($response->json('data', []))
            ->filter(fn (array $bank): bool => ($bank['active'] ?? false) && filled($bank['code'] ?? null))
            ->map(fn (array $bank): array => [
                'name' => (string) $bank['name'],
                'code' => (string) $bank['code'],
            ])
            ->sortBy('name')
            ->values()
            ->all();
    }

    /** @return array{account_name: string, account_number: string} */
    public function resolveAccountNumber(string $accountNumber, string $bankCode): array
    {
        $response = $this->http()->get('/bank/resolve', [
            'account_number' => $accountNumber,
            'bank_code' => $bankCode,
        ]);

        if (! $response->successful() || ! $response->json('status')) {
            throw new RuntimeException('Paystack could not verify that bank account. Check the bank and account number.');
        }

        return [
            'account_name' => (string) $response->json('data.account_name'),
            'account_number' => (string) $response->json('data.account_number'),
        ];
    }

    /** @param array<string, mixed> $details
     * @return array{subaccount_code: string, is_verified: bool}
     */
    public function createSubaccount(array $details): array
    {
        $response = $this->http()->post('/subaccount', $details);

        if (! $response->successful() || ! $response->json('status') || blank($response->json('data.subaccount_code'))) {
            throw new RuntimeException('Paystack could not create the hospital settlement account.');
        }

        return [
            'subaccount_code' => (string) $response->json('data.subaccount_code'),
            'is_verified' => (bool) $response->json('data.is_verified'),
        ];
    }

    /** @param array<string, mixed> $details
     * @return array{subaccount_code: string, is_verified: bool}
     */
    public function updateSubaccount(string $subaccountCode, array $details): array
    {
        $response = $this->http()->put('/subaccount/'.urlencode($subaccountCode), $details);

        if (! $response->successful() || ! $response->json('status') || blank($response->json('data.subaccount_code'))) {
            throw new RuntimeException('Paystack could not update the hospital settlement account.');
        }

        return [
            'subaccount_code' => (string) $response->json('data.subaccount_code'),
            'is_verified' => (bool) $response->json('data.is_verified'),
        ];
    }

    /**
     * Verify a payment reference with Paystack and normalize the response fields.
     *
     * @param  string  $reference  Reference previously submitted to Paystack.
     * @return array{status: string, amount_kobo: int, requested_amount_kobo: int, currency: string, reference: string} Verified gateway status and payment details.
     *
     * @throws RuntimeException When Paystack rejects the request or returns an unsuccessful response.
     */
    public function verify(string $reference): array
    {
        $response = $this->http()->get('/transaction/verify/'.urlencode($reference));

        if (! $response->successful() || ! $response->json('status')) {
            throw new RuntimeException('Paystack verify failed: '.$response->body());
        }

        $data = $response->json('data');

        return [
            'status' => $data['status'] ?? 'unknown',
            'amount_kobo' => (int) ($data['amount'] ?? 0),
            'requested_amount_kobo' => (int) ($data['requested_amount'] ?? $data['amount'] ?? 0),
            'currency' => $data['currency'] ?? '',
            'reference' => $data['reference'] ?? $reference,
        ];
    }

    /**
     * Compare a Paystack webhook signature against the raw request payload.
     *
     * Uses an HMAC-SHA512 digest and a timing-safe comparison. Returns false when
     * either the configured secret or supplied signature is absent.
     *
     * @param  string  $payload  Exact raw webhook request body.
     * @param  string|null  $signature  Signature header supplied by Paystack.
     * @return bool Whether the signature matches the configured secret.
     */
    public function validSignature(string $payload, ?string $signature): bool
    {
        $secret = $this->secretKey();

        return $secret
            && $signature
            && hash_equals(hash_hmac('sha512', $payload, $secret), $signature);
    }

    /**
     * Build the authenticated, JSON-accepting Paystack HTTP client.
     *
     * The client has a 20-second timeout and requires a configured secret key.
     *
     * @return PendingRequest Configured Laravel HTTP client.
     *
     * @throws RuntimeException When no secret key is available.
     */
    private function http(): PendingRequest
    {
        $secret = $this->secretKey();

        if (blank($secret)) {
            throw new RuntimeException('The platform Paystack secret key is not configured.');
        }

        return Http::baseUrl(config('services.paystack.base_url'))
            ->withToken($secret)
            ->acceptJson()
            ->timeout(20);
    }

    /**
     * Resolve the platform Paystack secret key.
     *
     * @return string|null Secret Paystack key, if configured.
     */
    private function secretKey(): ?string
    {
        return config('services.paystack.secret_key');
    }
}
