<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\HospitalModule;
use App\Models\HospitalPaymentAccount;
use App\Models\HospitalSetting;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\OnlinePayment;
use App\Models\Patient;
use App\Models\User;
use App\Services\OnlinePaymentService;
use App\Support\HospitalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HospitalPaymentAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_verify_and_link_a_hospital_settlement_account_as_a_platform_paystack_subaccount(): void
    {
        Config::set('services.paystack.secret_key', 'sk_platform_test_key');
        Http::fake([
            'https://api.paystack.co/bank/resolve*' => Http::response([
                'status' => true,
                'data' => ['account_name' => 'Example Hospital Limited', 'account_number' => '0123456789'],
            ]),
            'https://api.paystack.co/subaccount' => Http::response([
                'status' => true,
                'data' => ['subaccount_code' => 'ACCT_example123', 'is_verified' => false],
            ]),
        ]);

        $hospital = Hospital::create([
            'name' => 'Example Hospital',
            'slug' => 'example-settlement-hospital',
            'is_active' => true,
        ]);
        HospitalModule::create(['hospital_id' => $hospital->id, 'module' => 'online_payments', 'enabled' => true]);
        HospitalSetting::create(['hospital_id' => $hospital->id, 'name' => $hospital->name, 'email' => 'accounts@example.test']);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('settings.paystack.settlement-account.store'), [
                'settlement_bank_code' => '058',
                'settlement_bank_name' => 'Example Bank',
                'settlement_account_number' => '0123456789',
                'confirmed_account_name' => 'Example Hospital Limited',
            ])
            ->assertRedirect(route('settings.payment-account'))
            ->assertSessionHas('success');

        $account = HospitalPaymentAccount::where('hospital_id', $hospital->id)->firstOrFail();
        $this->assertSame('ACCT_example123', $account->paystack_subaccount_code);
        $this->assertSame('Example Hospital Limited', $account->settlement_account_name);
        $this->assertSame('0123456789', $account->settlement_account_number);
        $this->assertNotSame('0123456789', $account->getRawOriginal('settlement_account_number'));
        $this->actingAs($admin)
            ->get(route('settings.section', ['section' => 'payments']))
            ->assertOk()
            ->assertSee('Hospital settlement account')
            ->assertDontSee('Payment option');
        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/subaccount'
            && $request['settlement_bank'] === '058'
            && $request['account_number'] === '0123456789'
            && $request['percentage_charge'] === 0);
    }

    public function test_online_checkout_sends_hospital_subaccount_and_platform_fee_to_paystack(): void
    {
        Config::set('services.paystack.secret_key', 'sk_platform_test_key');
        Http::fake([
            'https://api.paystack.co/transaction/initialize' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/split-test'],
            ]),
        ]);

        $hospital = Hospital::create([
            'name' => 'Split Hospital',
            'slug' => 'split-payment-hospital',
            'is_active' => true,
        ]);
        app(HospitalContext::class)->set($hospital->id);
        $admin = User::factory()->create(['hospital_id' => $hospital->id, 'role' => Role::Admin, 'is_active' => true]);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'SPL-26-00001',
            'first_name' => 'Ada',
            'last_name' => 'Patient',
            'gender' => 'female',
            'date_of_birth' => '1990-01-01',
        ]);
        $invoice = Invoice::create(['hospital_id' => $hospital->id, 'patient_id' => $patient->id]);
        $item = InvoiceItem::create([
            'hospital_id' => $hospital->id,
            'invoice_id' => $invoice->id,
            'category' => 'platform_registration',
            'description' => 'Registration platform fee',
            'quantity' => 1,
            'unit_price' => 2000,
        ]);
        HospitalPaymentAccount::create([
            'hospital_id' => $hospital->id,
            'settlement_bank_code' => '058',
            'settlement_bank_name' => 'Example Bank',
            'settlement_account_number' => '0123456789',
            'settlement_account_name' => 'Split Hospital',
            'paystack_subaccount_code' => 'ACCT_splitHospital',
            'status' => 'active',
            'verified_at' => now(),
        ]);

        $checkoutUrl = app(OnlinePaymentService::class)->start($invoice, new Collection([$item]), $admin);

        $this->assertSame('https://checkout.paystack.com/split-test', $checkoutUrl);
        $this->assertDatabaseHas('online_payments', [
            'invoice_id' => $invoice->id,
            'platform_fee_amount' => 2000,
            'subaccount_code' => 'ACCT_splitHospital',
        ]);
        Http::assertSent(fn ($request) => $request->url() === 'https://api.paystack.co/transaction/initialize'
            && $request['amount'] === 200000
            && $request['subaccount'] === 'ACCT_splitHospital'
            && $request['transaction_charge'] === 200000);
    }

    public function test_online_payment_confirmation_queues_paid_platform_fee_item_for_sync(): void
    {
        Config::set('services.paystack.secret_key', 'sk_platform_test_key');
        Http::fake([
            'https://api.paystack.co/transaction/verify/platform-fee-sync-test' => Http::response([
                'status' => true,
                'data' => [
                    'status' => 'success',
                    'amount' => 200000,
                    'requested_amount' => 200000,
                    'currency' => 'NGN',
                    'reference' => 'platform-fee-sync-test',
                ],
            ]),
        ]);

        $hospital = Hospital::create([
            'name' => 'Offline Platform Fee Hospital',
            'slug' => 'offline-platform-fee-hospital',
            'is_active' => true,
            'offline_enabled' => true,
        ]);
        app(HospitalContext::class)->set($hospital->id);
        $patient = Patient::create([
            'hospital_id' => $hospital->id,
            'hospital_number' => 'OFFLINE-FEE-001',
            'first_name' => 'Ada',
            'last_name' => 'Patient',
            'gender' => 'female',
            'date_of_birth' => '1990-01-01',
        ]);
        $invoice = Invoice::create(['hospital_id' => $hospital->id, 'patient_id' => $patient->id]);
        $item = InvoiceItem::create([
            'hospital_id' => $hospital->id,
            'invoice_id' => $invoice->id,
            'category' => 'platform_registration',
            'description' => 'Registration platform fee',
            'quantity' => 1,
            'unit_price' => 2000,
        ]);
        config([
            'offline.is_local_server' => true,
            'offline.hospital_id' => (string) $hospital->id,
        ]);
        OnlinePayment::create([
            'patient_id' => $patient->id,
            'invoice_id' => $invoice->id,
            'reference' => 'platform-fee-sync-test',
            'amount' => 2000,
            'item_ids' => [$item->id],
        ]);

        $attempt = app(OnlinePaymentService::class)->confirm('platform-fee-sync-test');

        $this->assertSame('success', $attempt?->status);
        $this->assertNotNull($item->refresh()->payment_id);
        $queuedItem = DB::table('hospital_sync_outbox')
            ->where('hospital_id', $hospital->id)
            ->where('record_type', 'invoice_items')
            ->where('record_id', $item->id)
            ->latest('queue_order')
            ->first();
        $this->assertNotNull($queuedItem);
        $this->assertSame($item->payment_id, json_decode($queuedItem->payload, true, flags: JSON_THROW_ON_ERROR)['payment_id']);
    }
}
