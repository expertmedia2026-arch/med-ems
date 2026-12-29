<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\Hospital;
use App\Support\HospitalContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureSyncPersonalAccessToken
{
    public function __construct(private readonly HospitalContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();

        abort_unless($token instanceof PersonalAccessToken, 401, 'A hospital sync personal access token is required.');
        abort_unless($token->can('sync:patients'), 403, 'This token cannot upload patient records.');
        abort_unless($user?->hasRole(Role::Admin) && $user->hospital_id, 403, 'A hospital administrator token is required.');

        $hospital = Hospital::withoutGlobalScopes()->find($user->hospital_id);
        abort_unless($hospital?->is_active && $hospital->offline_enabled, 403, 'This hospital is not enabled for offline synchronization.');

        $this->context->set($user->hospital_id);

        return $next($request);
    }
}
