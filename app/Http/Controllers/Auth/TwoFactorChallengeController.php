<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Second sign-in step: a code from the authenticator app, or one of the recovery codes. */
class TwoFactorChallengeController extends Controller
{
    public const SESSION_KEY = 'login.two_factor';

    /** Time to type the code after the password before having to start over. */
    public const MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    public function create(Request $request): Response|RedirectResponse
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login');
        }

        return Inertia::render('auth/two-factor-challenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->with('status', 'La verificación venció. Ingresa de nuevo tu contraseña.');
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);

        $throttleKey = 'two-factor:'.$user->id;
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $minutes = (int) ceil(RateLimiter::availableIn($throttleKey) / 60);

            throw ValidationException::withMessages(['code' => "Demasiados intentos. Espera {$minutes} min e inténtalo de nuevo."]);
        }

        $usedRecovery = filled($validated['recovery_code'] ?? null);
        $passed = $usedRecovery
            ? TwoFactor::useRecoveryCode($user, $validated['recovery_code'])
            : filled($validated['code'] ?? null) && TwoFactor::verifyCode($user, $validated['code']);

        if (! $passed) {
            RateLimiter::hit($throttleKey, 600);
            AuditLog::record('auth.failed', 'Código de verificación en dos pasos incorrecto', $user, [], $user->company_id, $user);

            throw ValidationException::withMessages([
                $usedRecovery ? 'recovery_code' : 'code' => $usedRecovery ? 'Ese código de respaldo no es válido o ya se usó.' : 'El código no es correcto. Usa el que muestra ahora tu app.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $remember = (bool) $request->session()->pull(self::SESSION_KEY)['remember'];
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();

        if ($usedRecovery) {
            $left = count($user->fresh()->two_factor_recovery_codes ?? []);
            AuditLog::record('auth.recovery_code_used', "Entró con un código de respaldo (le quedan {$left})", $user, ['remaining' => $left], $user->company_id, $user);

            return redirect('/settings/security')->with('error', "Entraste con un código de respaldo. Te quedan {$left}: si perdiste tu celular, desactiva y vuelve a activar la verificación en dos pasos.");
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        $user = User::find($pending['id']);

        return $user?->hasTwoFactorEnabled() ? $user : null;
    }
}
