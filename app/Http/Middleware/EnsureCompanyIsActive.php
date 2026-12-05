<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks issuing new CPE for suspended companies. Documents already issued keep being sent to SUNAT
 * by the queue, because the law requires it regardless of the subscription.
 */
class EnsureCompanyIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->user()?->company;

        if ($company && ! $company->is_active) {
            return back()->with('error', 'Tu empresa está suspendida y no puede emitir nuevos comprobantes. Contacta a tu proveedor.');
        }

        return $next($request);
    }
}
