<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\PasswordResetService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $resetUrl = $notification->toMail($user)->actionUrl;

            return str_contains($resetUrl, 'account=')
                && ! str_contains($resetUrl, 'email=');
        });
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $account = app(PasswordResetService::class)->accountContext($user->email);
            $response = $this->get(route('password.reset', [
                'token' => $notification->token,
                'account' => $account,
            ]));

            $response->assertOk()
                ->assertSee($user->email)
                ->assertDontSee('name="email"', false)
                ->assertSee('name="account"', false);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/forgot-password', ['email' => $user->email]);

        Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
            $account = app(PasswordResetService::class)->accountContext($user->email);
            $response = $this->post('/reset-password', [
                'token' => $notification->token,
                'account' => $account,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }

    public function test_reset_submission_rejects_an_editable_email_field(): void
    {
        $user = User::factory()->create(['password' => 'original-password']);
        $token = Password::broker()->createToken($user);
        $account = app(PasswordResetService::class)->accountContext($user->email);

        $this->post('/reset-password', [
            'token' => $token,
            'account' => $account,
            'email' => 'another-account@example.test',
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('original-password', $user->refresh()->password));
    }

    public function test_tampered_account_context_cannot_reset_a_password(): void
    {
        $user = User::factory()->create(['password' => 'original-password']);
        $token = Password::broker()->createToken($user);

        $this->post('/reset-password', [
            'token' => $token,
            'account' => 'tampered-account-context',
            'password' => 'replacement-password',
            'password_confirmation' => 'replacement-password',
        ])->assertSessionHasErrors('token');

        $this->assertTrue(Hash::check('original-password', $user->refresh()->password));
    }
}
