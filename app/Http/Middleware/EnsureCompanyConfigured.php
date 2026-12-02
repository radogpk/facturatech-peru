<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyConfigured
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->user()?->company;
        if (! $company || empty($company->cdt_pem_path) || empty($company->sunat_sol_user)) {
            return redirect('/settings/company');
        }

        return $next($request);
    }
}
