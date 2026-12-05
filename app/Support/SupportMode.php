<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "Ver como el comercio": the platform admin sees a merchant's account exactly as its admin does, to give
 * support without asking for their password. Read-only and time-limited; it starts and ends in the
 * merchant's activity log, so the merchant can see when support looked.
 *
 * The platform admin stays the signed-in user: the merchant's user is only lent for each request
 * (see ApplySupportMode), so nothing in the session changes hands.
 */
final class SupportMode
{
    public const SESSION_KEY = 'support';

    public const MINUTES = 60;

    /** Requests that always run as the platform admin, so support can always be left. */
    public const EXIT_PATHS = ['support/stop', 'logout'];

    /** Null when the company has no users yet. */
    public static function start(Request $request, User $admin, Company $company): ?User
    {
        $target = User::query()
            ->where('company_id', $company->id)
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
        if ($target === null) {
            return null;
        }

        $request->session()->put(self::SESSION_KEY, [
            'company_id' => $company->id,
            'user_id' => $target->id,
            'expires_at' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ]);
        AuditLog::record('support.started', 'Soporte de la plataforma entró a ver la cuenta (solo lectura)', $company, ['as' => $target->email], $company->id, $admin);

        return $target;
    }

    public static function stop(Request $request, User $admin): ?int
    {
        $state = $request->session()->pull(self::SESSION_KEY);
        if ($state === null) {
            return null;
        }
        AuditLog::record('support.stopped', 'Soporte de la plataforma salió de la cuenta', null, [], $state['company_id'], $admin);

        return $state['company_id'];
    }

    /** @return array{company_id: int, user_id: int, expires_at: int}|null */
    public static function active(Request $request): ?array
    {
        $state = $request->hasSession() ? $request->session()->get(self::SESSION_KEY) : null;
        if ($state === null) {
            return null;
        }
        if ($state['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget(self::SESSION_KEY);

            return null;
        }

        return $state;
    }
}
