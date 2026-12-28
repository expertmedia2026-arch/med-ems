<x-app-layout>
    <x-slot name="header">Paystack settlement account</x-slot>

    <div class="mx-auto max-w-3xl space-y-5">
        <a href="{{ route('settings.section', ['section' => 'payments']) }}" class="text-sm font-semibold text-teal-700 hover:underline">← Back to payment settings</a>

        @if (session('success'))
            <div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
        @endif

        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6" x-data="settlementAccountForm()" x-init="loadBanks()">
            <h2 class="text-lg font-semibold text-slate-900">Link the hospital’s bank account</h2>
            <p class="mt-1 text-sm text-slate-600">Paystack will verify the account name and create or update this hospital’s subaccount under the platform Paystack account. The platform keeps its configured fee share and Paystack routes the remainder to this bank account.</p>

            @if ($paymentAccount)
                <div class="mt-5 rounded-lg border border-green-200 bg-green-50 p-4 text-sm">
                    <p class="font-semibold text-green-900">Current linked account: {{ $paymentAccount->settlement_account_name }}</p>
                    <p class="mt-1 text-green-800">{{ $paymentAccount->settlement_bank_name }} · account ending {{ substr($paymentAccount->settlement_account_number, -4) }}</p>
                    <p class="mt-1 text-xs {{ $paymentAccount->status === 'active' ? 'text-green-700' : 'text-amber-700' }}">{{ $paymentAccount->status === 'active' ? 'Bank account verified '.($paymentAccount->verified_at?->format('M j, Y') ?? '') : 'Settlement account setup needs attention.' }}</p>
                </div>
            @endif

            @if ($paymentAccount?->status === 'active')
                <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    <strong>Platform admin step:</strong> Paystack may hold the first payout to a new or updated subaccount until the platform owner verifies it in the Paystack Dashboard under Subaccounts. This does not prevent checkout, but the first hospital payout will wait for that review.
                </div>
            @endif

            <form method="POST" action="{{ route('settings.paystack.settlement-account.store') }}" class="mt-6 space-y-5">
                @csrf
                <div>
                    <label for="settlement_bank_code" class="block text-sm font-medium text-slate-700">Bank</label>
                    <select id="settlement_bank_code" name="settlement_bank_code" x-model="bankCode" @change="resetVerification()" required class="mt-1 block w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-600 focus:ring-teal-600">
                        <option value="">Select a bank</option>
                        <template x-for="bank in banks" :key="bank.code"><option :value="bank.code" x-text="bank.name"></option></template>
                    </select>
                    <input type="hidden" name="settlement_bank_name" :value="selectedBankName">
                    <p x-show="bankError" x-text="bankError" class="mt-1 text-sm text-red-700"></p>
                    @error('settlement_bank_code')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="settlement_account_number" class="block text-sm font-medium text-slate-700">Account number</label>
                    <input id="settlement_account_number" name="settlement_account_number" x-model="accountNumber" @input="resetVerification()" inputmode="numeric" pattern="[0-9]{10}" minlength="10" maxlength="10" required class="mt-1 block w-full rounded-lg border-slate-300 shadow-sm focus:border-teal-600 focus:ring-teal-600" placeholder="10 digits">
                    @error('settlement_account_number')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>

                <button type="button" @click="resolveAccount()" :disabled="resolving || !bankCode || accountNumber.length !== 10" class="rounded-lg border border-teal-700 px-4 py-2 text-sm font-semibold text-teal-800 disabled:cursor-not-allowed disabled:opacity-50">
                    <span x-show="!resolving">Verify account</span><span x-show="resolving" x-cloak>Verifying…</span>
                </button>
                <div x-show="resolvedName" x-cloak class="rounded-lg border border-teal-200 bg-teal-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-teal-800">Paystack verified account name</p>
                    <p class="mt-1 text-lg font-bold text-slate-900" x-text="resolvedName"></p>
                    <input type="hidden" name="confirmed_account_name" :value="resolvedName">
                </div>
                <p x-show="resolveError" x-text="resolveError" class="text-sm text-red-700"></p>

                <button type="submit" :disabled="!resolvedName" class="rounded-lg bg-teal-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-teal-800 disabled:cursor-not-allowed disabled:opacity-50">Save and link settlement account</button>
            </form>
        </section>
    </div>

    <script>
        function settlementAccountForm() {
            return {
                banks: [], bankCode: @js(old('settlement_bank_code', $paymentAccount?->settlement_bank_code ?? '')),
                accountNumber: @js(old('settlement_account_number')), resolvedName: @js(old('confirmed_account_name', '')),
                resolving: false, bankError: '', resolveError: '',
                get selectedBankName() { return this.banks.find((bank) => bank.code === this.bankCode)?.name ?? ''; },
                async loadBanks() {
                    try {
                        const response = await fetch(@js(route('settings.paystack.banks')), { headers: { Accept: 'application/json' } });
                        const result = await response.json();
                        if (!response.ok) throw new Error(result.message || 'Could not load banks.');
                        this.banks = result.banks;
                    } catch (error) { this.bankError = error.message; }
                },
                resetVerification() { this.resolvedName = ''; this.resolveError = ''; },
                async resolveAccount() {
                    this.resolving = true; this.resolveError = ''; this.resolvedName = '';
                    try {
                        const url = new URL(@js(route('settings.paystack.resolve-account')));
                        url.searchParams.set('settlement_bank_code', this.bankCode);
                        url.searchParams.set('settlement_account_number', this.accountNumber);
                        const response = await fetch(url, { headers: { Accept: 'application/json' } });
                        const result = await response.json();
                        if (!response.ok) throw new Error(result.message || result.errors?.settlement_account_number?.[0] || 'Could not verify this account.');
                        this.resolvedName = result.account_name;
                    } catch (error) { this.resolveError = error.message; }
                    finally { this.resolving = false; }
                },
            };
        }
    </script>
</x-app-layout>
