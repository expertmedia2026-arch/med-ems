<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AuthPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_resets_the_token_bound_account_without_accepting_an_email(): void
    {
        $user = User::factory()->create(['password' => 'original-password']);
        $user->createToken('existing-device');
        $token = Password::broker()->createToken($user);
        $account = app(PasswordResetService::class)->accountContext($user->email);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'account' => $account,
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertOk()
            ->assertJsonPath('message', __(Password::PASSWORD_RESET));

        $this->assertTrue(Hash::check('replacement-password', $user->refresh()->password));
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_api_rejects_email_input_on_password_reset(): void
    {
        $user = User::factory()->create(['password' => 'original-password']);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['account', 'email']);

        $this->assertTrue(Hash::check('original-password', $user->refresh()->password));
    }

    public function test_api_rejects_a_token_and_account_context_for_different_users(): void
    {
        $tokenOwner = User::factory()->create(['password' => 'token-owner-password']);
        $otherUser = User::factory()->create(['password' => 'other-user-password']);
        $token = Password::broker()->createToken($tokenOwner);
        $otherAccount = app(PasswordResetService::class)->accountContext($otherUser->email);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'account' => $otherAccount,
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('token');

        $this->assertTrue(Hash::check('token-owner-password', $tokenOwner->refresh()->password));
        $this->assertTrue(Hash::check('other-user-password', $otherUser->refresh()->password));
    }
}
