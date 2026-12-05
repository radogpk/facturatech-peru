<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The devices where a user is signed in, read from the database session store. Closing the others also
 * rotates the "remember me" token, so a stolen remember cookie cannot sign back in.
 */
final class ActiveSessions
{
    public static function supported(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * @return list<array{key: string, device: string, mobile: bool, ip: ?string, last_active: string, current: bool}>
     */
    public static function for(User $user, string $currentId): array
    {
        if (! self::supported()) {
            return [];
        }

        return self::query($user)
            ->orderByDesc('last_activity')
            ->limit(20)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $row) => [
                'key' => self::key($row->id),
                ...self::describe((string) $row->user_agent),
                'ip' => $row->ip_address,
                'last_active' => CarbonImmutable::createFromTimestamp($row->last_activity)->toIso8601String(),
                'current' => hash_equals($row->id, $currentId),
            ])
            ->all();
    }

    /** Signs the user out everywhere except this session. Returns how many sessions were closed. */
    public static function closeOthers(User $user, string $currentId): int
    {
        $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

        return self::supported() ? self::query($user)->where('id', '!=', $currentId)->delete() : 0;
    }

    /** "Chrome en Windows", "Safari en iPhone"… enough for the user to recognize the device. */
    public static function describe(string $agent): array
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Navegador',
        };
        $platform = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return [
            'device' => $platform ? "{$browser} en {$platform}" : $browser,
            'mobile' => in_array($platform, ['iPhone', 'Android'], true) || str_contains($agent, 'Mobile'),
        ];
    }

    private static function query(User $user)
    {
        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->getTimestamp());
    }

    /** Session ids are credentials: the page only ever sees a hash of them. */
    private static function key(string $id): string
    {
        return substr(hash_hmac('sha256', $id, (string) config('app.key')), 0, 16);
    }
}
