<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform operator (the SaaS owner), independent of any tenant company. This account can suspend every
 * company and read every document, so a password alone is not enough to use it.
 */
class EnsurePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless((bool) $user?->is_platform_admin, 403);

        if (config('auth.platform_requires_two_factor') && ! $user->hasTwoFactorEnabled()) {
            return redirect('/settings/security')->with('error', 'Activa la verificación en dos pasos para entrar al panel de plataforma.');
        }

        return $next($request);
    }
}
