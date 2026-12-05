<?php

namespace App\Support;

use App\Models\User;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Cache;

/** Enrolment and checks of the second sign-in step. The secret never leaves the server except in the QR. */
final class TwoFactor
{
    public const RECOVERY_CODES = 8;

    /** Starts (or restarts) enrolment: the secret is stored but not required until a code confirms it. */
    public static function begin(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => Totp::generateSecret(),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /** @return list<string>|null the recovery codes to show once, or null if the code is wrong */
    public static function confirm(User $user, string $code): ?array
    {
        if (! $user->two_factor_secret || ! self::verifyCode($user, $code)) {
            return null;
        }

        $codes = self::newRecoveryCodes($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $codes;
    }

    public static function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /** A code from the app, accepted once: a code seen over someone's shoulder cannot be replayed. */
    public static function verifyCode(User $user, string $code): bool
    {
        $step = $user->two_factor_secret ? Totp::verify($user->two_factor_secret, $code) : null;

        return $step !== null && Cache::add("two-factor-used:{$user->id}:{$step}", true, now()->addMinutes(5));
    }

    /** A recovery code works once and is then deleted. */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $hash = self::hash($code);
        $remaining = $user->two_factor_recovery_codes ?? [];
        if (! in_array($hash, $remaining, true)) {
            return false;
        }

        $user->forceFill(['two_factor_recovery_codes' => array_values(array_diff($remaining, [$hash]))])->save();

        return true;
    }

    /** @return list<string> plain codes: shown once, only their hashes are stored */
    public static function newRecoveryCodes(User $user): array
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // no 0/O or 1/I to misread
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        $user->forceFill(['two_factor_recovery_codes' => array_map(self::hash(...), $codes)])->save();

        return $codes;
    }

    public static function qrSvg(User $user): string
    {
        return (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => true,
        ])))->render(Totp::uri((string) $user->two_factor_secret, $user->email, (string) config('app.name')));
    }

    private static function hash(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''));
    }
}
