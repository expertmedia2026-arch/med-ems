<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Hospital;
use App\Models\HospitalSetting;
use App\Models\User;
use App\Services\PaystackGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HospitalPaymentSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_hospital_name_changes_update_the_platform_hospital_and_notify_global_admins(): void
    {
        $hospital = Hospital::create([
            'name' => 'Original Hospital',
            'slug' => 'original-hospital',
            'is_active' => true,
        ]);
        $hospitalAdmin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $hospitalAdmin->hospital()->associate($hospital);
        $hospitalAdmin->save();
        HospitalSetting::create([
            'hospital_id' => $hospital->id,
            'name' => 'Original Hospital',
        ]);

        $globalAdmin = User::factory()->create(['role' => Role::Admin, 'is_active' => true]);
        $globalAdmin->is_global_admin = true;
        $globalAdmin->save();

        $this->actingAs($hospitalAdmin)
            ->put(route('settings.update'), ['name' => 'Updated Hospital'])
            ->assertRedirect(route('settings.edit'));

        $this->assertDatabaseHas('hospitals', [
            'id' => $hospital->id,
            'name' => 'Updated Hospital',
        ]);
        $this->assertDatabaseHas('hospital_settings', [
            'hospital_id' => $hospital->id,
            'name' => 'Updated Hospital',
        ]);

        $notification = $globalAdmin->notifications()->firstOrFail();
        $this->assertSame('Hospital name updated', $notification->data['title']);
        $this->assertSame('The hospital name changed from Original Hospital to Updated Hospital.', $notification->data['message']);
        $this->assertSame(route('global-admin.hospitals.edit', $hospital), $notification->data['url']);

        $this->actingAs($globalAdmin)
            ->get(route('global-admin.dashboard'))
            ->assertOk()
            ->assertSee('Updated Hospital')
            ->assertSee(route('notifications.latest'), false);
    }

    public function test_hospital_admin_cannot_set_paystack_keys_and_gateway_uses_platform_key(): void
    {
        $platformSecret = 'sk_live_platform_secret_value';
        Config::set('services.paystack.secret_key', $platformSecret);
        Http::fake([
            'https://api.paystack.co/*' => Http::response([
                'status' => true,
                'data' => ['authorization_url' => 'https://checkout.paystack.com/test'],
            ]),
        ]);

        $hospital = Hospital::create([
            'name' => 'Test Hospital',
            'slug' => 'payment-settings-test-hospital',
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'hospital_id' => $hospital->id,
            'role' => Role::Admin,
            'is_active' => true,
        ]);
        $this->actingAs($admin)
            ->put(route('settings.update.section', ['section' => 'payments']), [
                'registration_fee' => 2000,
                'emergency_fee' => 0,
                'mortuary_intake_fee' => 0,
                'mortuary_daily_storage_fee' => 0,
                'state_mortuary_tax_daily_fee' => 0,
                'oxygen_per_administration_fee' => 0,
                'nebulizer_fee_per_three_uses' => 0,
                'sugar_check_fee' => 0,
                'maternity_vaginal_delivery_fee' => 0,
                'maternity_assisted_delivery_fee' => 0,
                'maternity_cesarean_delivery_fee' => 0,
                'maternity_other_delivery_fee' => 0,
                'maternity_delivery_pack_fee' => 0,
                'paystack_public_key' => 'pk_hospital_must_not_be_saved',
                'paystack_secret_key' => 'sk_hospital_must_not_be_saved',
            ])
            ->assertRedirect(route('settings.section', ['section' => 'payments']));

        $this->assertFalse(Schema::hasColumn('hospital_settings', 'paystack_secret_key'));
        $this->assertFalse(Schema::hasColumn('hospital_settings', 'paystack_public_key'));
        $this->assertFalse(Schema::hasColumn('hospital_settings', 'payment_gateway'));
        $this->get(route('settings.section', ['section' => 'payments']))
            ->assertDontSee('Paystack credentials')
            ->assertDontSee('Payment option')
            ->assertDontSee('pk_hospital_must_not_be_saved');

        $checkoutUrl = app(PaystackGateway::class)->initialize(
            email: 'patient@example.test',
            amountKobo: 200000,
            reference: 'HMS-TEST',
            callbackUrl: 'https://hospital.test/callback',
        );

        $this->assertSame('https://checkout.paystack.com/test', $checkoutUrl);
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer '.$platformSecret));
    }

    public function test_hospital_admin_can_configure_maternity_fees_in_web_and_api_settings(): void
    {
        $hospital = Hospital::create([
            'name' => 'Maternity Fees Hospital',
            'slug' => 'maternity-fees-hospital',
            'is_active' => true,
        ]);
        $admin = User::factory()->create([
            'role' => Role::Admin,
            'is_active' => true,
            'hospital_id' => $hospital->id,
        ]);
        HospitalSetting::create([
            'hospital_id' => $hospital->id,
            'name' => $hospital->name,
        ]);
        $fees = [
            'maternity_vaginal_delivery_fee' => 14500,
            'maternity_assisted_delivery_fee' => 17500,
            'maternity_cesarean_delivery_fee' => 35000,
            'maternity_other_delivery_fee' => 20000,
            'maternity_delivery_pack_fee' => 2800,
        ];

        $this->actingAs($admin)
            ->put(route('settings.update.section', ['section' => 'payments']), [
                'registration_fee' => 0,
                'emergency_fee' => 0,
                'mortuary_intake_fee' => 0,
                'mortuary_daily_storage_fee' => 0,
                'state_mortuary_tax_daily_fee' => 0,
                'oxygen_per_administration_fee' => 0,
                'nebulizer_fee_per_three_uses' => 0,
                'sugar_check_fee' => 0,
                ...$fees,
            ])
            ->assertRedirect(route('settings.section', ['section' => 'payments']));

        $this->assertDatabaseHas('hospital_settings', [
            'hospital_id' => $hospital->id,
            ...$fees,
        ]);
        $this->get(route('settings.section', ['section' => 'payments']))
            ->assertOk()
            ->assertSee('Maternity delivery charges')
            ->assertSee('14500');

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/admin/hospital-settings')
            ->assertOk()
            ->assertJsonPath('data.maternity_vaginal_delivery_fee', 14500)
            ->assertJsonPath('data.maternity_assisted_delivery_fee', 17500)
            ->assertJsonPath('data.maternity_cesarean_delivery_fee', 35000)
            ->assertJsonPath('data.maternity_other_delivery_fee', 20000)
            ->assertJsonPath('data.maternity_delivery_pack_fee', 2800);
    }
}
