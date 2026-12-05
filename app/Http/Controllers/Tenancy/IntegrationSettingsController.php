<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Company;
use App\Support\PublicUrlGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** API tokens and webhook endpoint that connect an external system (e.g. the delivery app) to one company. */
class IntegrationSettingsController extends Controller
{
    public function edit(Request $request): Response
    {
        $company = $this->adminCompany($request);

        return Inertia::render('settings/Integrations', [
            'tokens' => ApiToken::where('company_id', $company->id)
                ->latest('id')
                ->get(['id', 'name', 'token_prefix', 'last_used_at', 'revoked_at', 'created_at']),
            'webhook' => [
                'url' => $company->webhook_url,
                'has_secret' => ! empty($company->webhook_secret_enc),
            ],
            'apiBaseUrl' => url('/api/v1'),
            'newToken' => $request->session()->get('newToken'),
            'newWebhookSecret' => $request->session()->get('newWebhookSecret'),
        ]);
    }

    public function storeToken(Request $request): RedirectResponse
    {
        $company = $this->adminCompany($request);
        $validated = $request->validate(['name' => ['required', 'string', 'max:100']]);

        [$token, $plain] = ApiToken::issue($company, $validated['name'], $request->user());
        AuditLog::record('api_token.created', "Creó el token de API {$token->name}", $token, [], $company->id);

        return redirect('/settings/integrations')
            ->with('newToken', $plain)
            ->with('success', 'Token creado. Cópialo ahora: no se volverá a mostrar.');
    }

    public function revokeToken(Request $request, int $id): RedirectResponse
    {
        $company = $this->adminCompany($request);

        $token = ApiToken::where('company_id', $company->id)->whereKey($id)->whereNull('revoked_at')->first();
        if ($token !== null) {
            $token->forceFill(['revoked_at' => now()])->save();
            AuditLog::record('api_token.revoked', "Revocó el token de API {$token->name}", $token, [], $company->id);
        }

        return redirect('/settings/integrations')->with('success', 'Token revocado.');
    }

    public function updateWebhook(Request $request): RedirectResponse
    {
        $company = $this->adminCompany($request);
        $validated = $request->validate([
            'url' => ['nullable', 'url:https', 'max:500'],
            'rotate_secret' => ['boolean'],
        ]);

        $url = $validated['url'] ?? null;
        if ($url !== null) {
            $this->assertPublicHost($url);
        }

        $redirect = redirect('/settings/integrations');
        $mustCreateSecret = $url !== null && (empty($company->webhook_secret_enc) || ($validated['rotate_secret'] ?? false));

        $company->webhook_url = $url;
        if ($url === null) {
            $company->webhook_secret_enc = null;
        } elseif ($mustCreateSecret) {
            $secret = 'whsec_'.Str::random(40);
            $company->webhook_secret_enc = $secret;
            $redirect->with('newWebhookSecret', $secret);
        }
        $company->save();
        AuditLog::record(
            $url ? 'webhook.updated' : 'webhook.disabled',
            $url ? "Configuró el webhook {$url}".($mustCreateSecret ? ' con un secreto nuevo' : '') : 'Desactivó el webhook',
            $company,
            array_filter(['url' => $url, 'new_secret' => $mustCreateSecret ?: null]),
            $company->id,
        );

        return $redirect->with('success', $url ? 'Webhook guardado.' : 'Webhook desactivado.');
    }

    private function adminCompany(Request $request): Company
    {
        $user = $request->user();
        abort_unless($user->role === 'admin', 403);

        return $user->company;
    }

    /** Rejects obvious internal targets so a tenant cannot make the server call its own network. */
    private function assertPublicHost(string $url): void
    {
        if (PublicUrlGuard::resolvePublicIp($url) === null) {
            throw ValidationException::withMessages(['url' => 'El webhook debe apuntar a un dominio público que exista.']);
        }
    }
}
