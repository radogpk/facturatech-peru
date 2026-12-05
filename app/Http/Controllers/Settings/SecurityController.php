<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\ActiveSessions;
use App\Support\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** "Mi cuenta": password and two-step verification of the signed-in user. */
class SecurityController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $pending = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;

        return Inertia::render('settings/Security', [
            'twoFactor' => [
                'enabled' => $user->hasTwoFactorEnabled(),
                'enabled_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                'recovery_codes_left' => count($user->two_factor_recovery_codes ?? []),
                'pending' => $pending,
                'qr' => $pending ? TwoFactor::qrSvg($user) : null,
                'secret' => $pending ? trim(chunk_split((string) $user->two_factor_secret, 4, ' ')) : null,
            ],
            'required' => $user->is_platform_admin && config('auth.platform_requires_two_factor'),
            'recoveryCodes' => $request->session()->get('recoveryCodes'),
            'sessions' => ActiveSessions::supported() ? ActiveSessions::for($user, $request->session()->getId()) : null,
        ]);
    }

    /** "Cerrar las otras sesiones": a lost phone or a shared computer stops having access. */
    public function destroyOtherSessions(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();

        $closed = ActiveSessions::closeOthers($user, $request->session()->getId());
        AuditLog::record('auth.sessions_closed', "Cerró sus otras sesiones ({$closed})", $user, [], $user->company_id);

        return back()->with('success', $closed === 1 ? 'Se cerró 1 sesión en otro dispositivo.' : "Se cerraron {$closed} sesiones en otros dispositivos.");
    }

    public function enable(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        if ($user->hasTwoFactorEnabled()) {
            return back()->with('error', 'La verificación en dos pasos ya está activa.');
        }

        TwoFactor::begin($user);

        return back();
    }

    public function confirm(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $user = $request->user();

        $codes = $user->hasTwoFactorEnabled() ? null : TwoFactor::confirm($user, $validated['code']);
        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'El código no es correcto. Revisa que la hora de tu celular sea automática y usa el código que muestra ahora.']);
        }

        AuditLog::record('auth.two_factor_enabled', 'Activó la verificación en dos pasos', $user, [], $user->company_id);

        return redirect('/settings/security')
            ->with('recoveryCodes', $codes)
            ->with('success', 'Verificación en dos pasos activada. Guarda tus códigos de respaldo.');
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        abort_unless($user->hasTwoFactorEnabled(), 422);

        $codes = TwoFactor::newRecoveryCodes($user);
        AuditLog::record('auth.recovery_codes_regenerated', 'Generó nuevos códigos de respaldo', $user, [], $user->company_id);

        return redirect('/settings/security')
            ->with('recoveryCodes', $codes)
            ->with('success', 'Nuevos códigos de respaldo generados: los anteriores ya no sirven.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $user = $request->user();
        $wasEnabled = $user->hasTwoFactorEnabled();
        // Cancelling an unfinished activation changes nothing at sign-in; turning it off does.
        if ($wasEnabled) {
            $request->validate(['password' => ['required', 'current_password']]);
        }

        TwoFactor::disable($user);
        if ($wasEnabled) {
            AuditLog::record('auth.two_factor_disabled', 'Desactivó la verificación en dos pasos', $user, [], $user->company_id);
        }

        return redirect('/settings/security')->with('success', $wasEnabled ? 'Verificación en dos pasos desactivada.' : 'Activación cancelada.');
    }
}
