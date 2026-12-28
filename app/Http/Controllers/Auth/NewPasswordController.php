<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\PasswordResetService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Presents password reset forms and processes validated reset-token submissions.
 */
class NewPasswordController extends Controller
{
    /**
     * Display the password reset view.
     */
    public function create(Request $request, PasswordResetService $passwords): View
    {
        $token = (string) $request->route('token');
        $account = $passwords->verifiedAccount(
            $token,
            $request->query('account'),
            $request->query('email'),
        );

        abort_unless($account, 404, 'This password reset link is invalid or has expired.');

        return view('auth.reset-password', [
            'token' => $token,
            'account' => $account['account'],
            'email' => $account['email'],
        ]);
    }

    /**
     * Handle an incoming new password request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, PasswordResetService $passwords): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'account' => ['required', 'string', 'max:2048'],
            'email' => ['prohibited'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $status = $passwords->reset($data['token'], $data['account'], $data['password']);

        // If the password was successfully reset, we will redirect the user back to
        // the application's home authenticated view. If there is an error we can
        // redirect them back to where they came from with their error message.
        return $status == Password::PASSWORD_RESET
                    ? redirect()->route('login')->with('status', __($status))
                    : back()->withErrors(['token' => __($status)]);
    }
}
