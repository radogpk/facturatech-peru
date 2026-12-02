<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Modules\Tenancy\Services\CertificateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CompanySettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        $company = $request->user()->company()->with('series')->firstOrFail();

        return Inertia::render('settings/Company', [
            'company' => [
                'id' => $company->id,
                'ruc' => $company->ruc,
                'razon_social' => $company->razon_social,
                'nombre_comercial' => $company->nombre_comercial,
                'direccion' => $company->direccion,
                'ubigeo' => $company->ubigeo,
                'cta_detraccion' => $company->cta_detraccion,
                'sunat_sol_user' => $company->sunat_sol_user,
                'sunat_env' => $company->sunat_env,
                'has_cdt' => ! empty($company->cdt_pem_path),
                'cdt_expires_at' => $company->cdt_expires_at?->toIso8601String(),
                'series' => $company->series,
            ],
        ]);
    }

    public function update(Request $request, CertificateService $certService): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403);

        $validated = $request->validate([
            'ruc' => ['required', 'digits:11'],
            'razon_social' => ['required', 'string', 'max:255'],
            'nombre_comercial' => ['nullable', 'string', 'max:255'],
            'direccion' => ['required', 'string', 'max:255'],
            'ubigeo' => ['required', 'digits:6'],
            'cta_detraccion' => ['nullable', 'string', 'max:40'],
            'sunat_sol_user' => ['required', 'string', 'max:50'],
            'sunat_sol_pass' => ['nullable', 'string', 'max:100'],
            'sunat_env' => ['required', 'in:beta,prod'],
            'cdt_file' => ['nullable', 'file', 'max:2048'],
            'cdt_password' => ['nullable', 'string', 'max:100'],
        ]);

        $company = $request->user()->company;
        $updateData = [
            'ruc' => $validated['ruc'],
            'razon_social' => $validated['razon_social'],
            'nombre_comercial' => $validated['nombre_comercial'] ?? null,
            'direccion' => $validated['direccion'],
            'ubigeo' => $validated['ubigeo'],
            'cta_detraccion' => $validated['cta_detraccion'] ?? null,
            'sunat_sol_user' => $validated['sunat_sol_user'],
            'sunat_env' => $validated['sunat_env'],
        ];

        if (! empty($validated['sunat_sol_pass'])) {
            $updateData['sunat_sol_pass_enc'] = $validated['sunat_sol_pass'];
        }

        $company->update($updateData);

        if ($request->hasFile('cdt_file')) {
            $content = file_get_contents($request->file('cdt_file')->getRealPath());
            $ext = strtolower($request->file('cdt_file')->getClientOriginalExtension());
            if ($ext === 'pem') {
                $certService->installFromPem($company, $content);
            } else {
                $certService->installFromPkcs12($company, $content, (string) ($validated['cdt_password'] ?? ''));
            }
        }

        $certService->seedDefaultSeries($company);

        return redirect('/settings/company')->with('success', 'Configuración guardada.');
    }
}
