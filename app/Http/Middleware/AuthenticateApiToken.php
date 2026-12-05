<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Support\TenantContext;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates "Authorization: Bearer ft_..." integration tokens and pins the request to the token's company.
 * Implements AuthenticatesRequests so the framework runs it before throttling.
 */
class AuthenticateApiToken implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->bearerToken();
        $token = $plain !== '' ? ApiToken::findActive($plain) : null;

        if ($token === null) {
            return response()->json(['message' => 'Token de API inválido o revocado.'], 401);
        }

        $company = $token->company;
        if ($company === null) {
            return response()->json(['message' => 'Token de API inválido o revocado.'], 401);
        }

        // Suspended companies can still check the status of documents already issued, but not issue new ones.
        if (! $company->is_active && ! $request->isMethodSafe()) {
            return response()->json(['message' => 'La empresa está suspendida. Contacta a tu proveedor.'], 403);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        TenantContext::set($company->id);
        $request->attributes->set('api_token', $token);
        $request->attributes->set('company', $company);

        try {
            return $next($request);
        } finally {
            TenantContext::clear();
        }
    }
}
