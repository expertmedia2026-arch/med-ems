<?php

namespace App\Http\Middleware;

use App\Models\Hospital;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class KeepOfflineHospitalsReadOnlyOnline
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('offline.is_local_server') || $request->isMethodSafe()) {
            return $next($request);
        }

        $hospitalId = $request->user()?->hospital_id;
        if ($hospitalId && Hospital::query()->whereKey($hospitalId)->where('offline_enabled', true)->exists()) {
            abort(409, 'This hospital is configured for offline mode. Make changes on its local server and sync them online.');
        }

        return $next($request);
    }
}
