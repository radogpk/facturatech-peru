<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Series;
use App\Modules\Tenancy\Services\CertificateService;
use App\Modules\Tenancy\Services\UbigeoCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CompanySettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        $company = $request->user()->company()->with('series')->first();
        $usedSeriesPrefixes = $company
            ? Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('sunat_env', $company->sunat_env)
                ->distinct()
                ->pluck('series')
                ->all()
            : [];

        return Inertia::render('settings/Company', [
            'ubigeos' => UbigeoCatalog::all(),
            'company' => $company ? [
                'id' => $company->id,
                'ruc' => $company->ruc,
                'razon_social' => $company->razon_social,
                'nombre_comercial' => $company->nombre_comercial,
                'direccion' => $company->direccion,
                'ubigeo' => $company->ubigeo,
                'departamento' => $company->departamento,
                'provincia' => $company->provincia,
                'distrito' => $company->distrito,
                'cta_detraccion' => $company->cta_detraccion,
                'sunat_sol_user' => $company->sunat_sol_user,
                'has_sol_pass' => ! empty($company->sunat_sol_pass_enc),
                'sunat_env' => $company->sunat_env,
                'has_cdt' => ! empty($company->cdt_pem_path),
                'cdt_expires_at' => $company->cdt_expires_at?->toIso8601String(),
                'series' => $company->series->map(fn (Series $series) => [
                    'id' => $series->id,
                    'doc_type' => $series->doc_type,
                    'prefix' => $series->prefix,
                    'current_number' => $series->current_number,
                    'is_active' => $series->is_active,
                    'can_edit_correlative' => ! in_array($series->prefix, $usedSeriesPrefixes, true),
                ])->values(),
            ] : [
                'id' => null,
                'ruc' => '',
                'razon_social' => '',
                'nombre_comercial' => '',
                'direccion' => '',
                'ubigeo' => '150101',
                'departamento' => 'LIMA',
                'provincia' => 'LIMA',
                'distrito' => 'LIMA',
                'cta_detraccion' => '',
                'sunat_sol_user' => '',
                'has_sol_pass' => false,
                'sunat_env' => 'beta',
                'has_cdt' => false,
                'cdt_expires_at' => null,
                'series' => [],
            ],
        ]);
    }

    public function update(Request $request, CertificateService $certService): RedirectResponse
    {
        $user = $request->user();
        $company = $user->company;
        if ($company !== null) {
            abort_unless($user->role === 'admin', 403);
        }

        $validated = $request->validate([
            'ruc' => ['required', 'digits:11', Rule::unique('companies', 'ruc')->ignore($company?->id)],
            'razon_social' => ['required', 'string', 'max:255'],
            'nombre_comercial' => ['nullable', 'string', 'max:255'],
            'direccion' => ['required', 'string', 'max:255'],
            'ubigeo' => [
                'required',
                'digits:6',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! UbigeoCatalog::exists((string) $value)) {
                        $fail('El ubigeo ingresado no existe en el catálogo INEI.');
                    }
                },
            ],
            'cta_detraccion' => ['nullable', 'string', 'max:40'],
            'sunat_sol_user' => ['required', 'string', 'max:50'],
            'sunat_sol_pass' => [
                Rule::requiredIf(fn () => $company === null || empty($company->sunat_sol_pass_enc)),
                'nullable',
                'string',
                'max:100',
            ],
            'sunat_env' => ['required', 'in:beta,prod'],
            'cdt_file' => ['nullable', 'file', 'max:2048'],
            'cdt_password' => ['nullable', 'string', 'max:100'],
            'series_numbers' => ['nullable', 'array'],
            'series_numbers.*' => ['nullable', 'integer', 'min:0', 'max:99999999'],
        ]);

        $ubigeoInfo = UbigeoCatalog::find($validated['ubigeo']);

        $updateData = [
            'ruc' => $validated['ruc'],
            'razon_social' => $validated['razon_social'],
            'nombre_comercial' => $validated['nombre_comercial'] ?? null,
            'direccion' => $validated['direccion'],
            'ubigeo' => $validated['ubigeo'],
            'departamento' => $ubigeoInfo['departamento'] ?? null,
            'provincia' => $ubigeoInfo['provincia'] ?? null,
            'distrito' => $ubigeoInfo['distrito'] ?? null,
            'cta_detraccion' => $validated['cta_detraccion'] ?? null,
            'sunat_sol_user' => $validated['sunat_sol_user'],
            'sunat_env' => $validated['sunat_env'],
        ];

        if (! empty($validated['sunat_sol_pass'])) {
            $updateData['sunat_sol_pass_enc'] = $validated['sunat_sol_pass'];
        }

        $uploadedFile = $request->file('cdt_file');
        $certContent = $uploadedFile ? file_get_contents($uploadedFile->getRealPath()) : null;
        $certExt = $uploadedFile ? strtolower($uploadedFile->getClientOriginalExtension()) : null;

        $isNew = $company === null;
        $changed = [];

        $company = DB::transaction(function () use ($user, $company, $updateData, $certContent, $certExt, $validated, $certService, &$changed): Company {
            if ($company === null) {
                $company = Company::create($updateData);
                $user->forceFill([
                    'company_id' => $company->id,
                    'role' => 'admin',
                ])->save();
            } else {
                $company->fill($updateData);
                $changed = array_keys($company->getDirty());
                $company->save();

                if (in_array('sunat_env', $changed, true)) {
                    $this->continueNumberingIn($company);
                }
            }

            if ($certContent !== null) {
                if ($certExt === 'pem') {
                    $certService->installFromPem($company, $certContent);
                } else {
                    $certService->installFromPkcs12($company, $certContent, (string) ($validated['cdt_password'] ?? ''));
                }
            }

            $certService->seedDefaultSeries($company);
            $certService->seedDefaultCustomer($company);

            // The form always sends the counters it was showing, which belong to the previous environment.
            $numbers = in_array('sunat_env', $changed, true) ? [] : ($validated['series_numbers'] ?? []);
            foreach ($numbers as $seriesId => $startingNumber) {
                if ($startingNumber === null || $startingNumber === '') {
                    continue;
                }

                $series = Series::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->whereKey((int) $seriesId)
                    ->first();

                if ($series === null) {
                    continue;
                }

                $hasInvoices = Invoice::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('sunat_env', $company->sunat_env)
                    ->where('series', $series->prefix)
                    ->exists();

                if (! $hasInvoices) {
                    $series->update(['current_number' => (int) $startingNumber]);
                }
            }

            return $company;
        });

        // Field names only: the SOL password and certificate never go to the log.
        $changed = array_map(fn (string $field) => $field === 'sunat_sol_pass_enc' ? 'sunat_sol_pass' : $field, $changed);
        if ($certContent !== null) {
            $changed[] = 'certificate';
        }
        if ($isNew || $changed !== []) {
            AuditLog::record(
                $isNew ? 'company.registered' : 'company.updated',
                $isNew ? "Registró la empresa {$company->razon_social} (RUC {$company->ruc})" : 'Actualizó la configuración de la empresa: '.implode(', ', $changed),
                $company,
                array_filter(['fields' => $changed, 'sunat_env' => $company->sunat_env, 'cdt_expires_at' => $certContent !== null ? $company->cdt_expires_at?->toDateString() : null]),
                $company->id,
            );
        }

        return redirect('/settings/company')->with('success', 'Configuración guardada.');
    }

    /**
     * Each environment keeps its own numbering: going to production starts after the last production
     * document (B001-1 on the first switch), not after the beta tests.
     */
    private function continueNumberingIn(Company $company): void
    {
        $series = Series::withoutGlobalScopes()->where('company_id', $company->id)->lockForUpdate()->get();

        foreach ($series as $row) {
            $row->update(['current_number' => (int) Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('sunat_env', $company->sunat_env)
                ->where('series', $row->prefix)
                ->max('number')]);
        }
    }
}
