<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SupportMode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * While the platform admin is in support mode, each request runs as the merchant's user and may only read.
 * The admin is put back before the session is saved, so the session never belongs to the merchant.
 */
class ApplySupportMode
{
    public function handle(Request $request, Closure $next): Response
    {
        $state = SupportMode::active($request);
        $admin = $state ? Auth::user() : null;

        if ($state === null || $request->is(...SupportMode::EXIT_PATHS)) {
            return $next($request);
        }

        $target = $admin?->is_platform_admin ? User::find($state['user_id']) : null;
        if ($target === null || $target->company_id !== $state['company_id']) {
            $request->session()->forget(SupportMode::SESSION_KEY);

            return $next($request);
        }

        if (! $request->isMethodSafe()) {
            // 303 so the browser follows with a GET even after a PATCH or DELETE.
            return back(303)->with('error', 'Modo soporte: solo puedes ver. Para cambiar algo, pídeselo al comercio o sal del modo soporte.');
        }

        Auth::setUser($target);
        $request->attributes->set('support_admin', $admin);
        try {
            return $next($request);
        } finally {
            Auth::setUser($admin);
        }
    }
}
