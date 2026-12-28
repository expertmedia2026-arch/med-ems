<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use JsonException;

class PasswordResetService
{
    /** Create an opaque reset-account reference that can safely travel with the reset token. */
    public function accountContext(string $email): string
    {
        return Crypt::encryptString(json_encode([
            'purpose' => 'password_reset',
            'email' => $email,
            'version' => 1,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Resolve and verify a reset link before rendering its form.
     *
     * The legacy email fallback keeps already-delivered links usable, but the
     * resulting form is upgraded to the opaque account-context contract.
     *
     * @return array{email: string, account: string}|null
     */
    public function verifiedAccount(
        string $token,
        ?string $accountContext = null,
        ?string $legacyEmail = null,
    ): ?array {
        $email = $accountContext
            ? $this->emailFromContext($accountContext)
            : $legacyEmail;

        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $user = User::withoutGlobalScope('hospital')->where('email', $email)->first();
        if (! $user || ! Password::broker()->tokenExists($user, $token)) {
            return null;
        }

        return [
            'email' => $user->getEmailForPasswordReset(),
            'account' => $accountContext ?: $this->accountContext($user->getEmailForPasswordReset()),
        ];
    }

    /** Reset the token-bound account and revoke every existing API token. */
    public function reset(string $token, string $accountContext, string $password): string
    {
        $email = $this->emailFromContext($accountContext);
        if ($email === null) {
            return Password::INVALID_TOKEN;
        }

        return Password::reset(
            ['email' => $email, 'password' => $password, 'token' => $token],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                $user->tokens()->delete();

                event(new PasswordReset($user));
            },
        );
    }

    private function emailFromContext(string $accountContext): ?string
    {
        try {
            $payload = json_decode(Crypt::decryptString($accountContext), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return null;
        }

        if (($payload['purpose'] ?? null) !== 'password_reset' || ($payload['version'] ?? null) !== 1) {
            return null;
        }

        $email = $payload['email'] ?? null;

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
