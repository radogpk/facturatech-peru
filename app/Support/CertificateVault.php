<?php

namespace App\Support;

use Illuminate\Support\Facades\Crypt;

/**
 * Stores the company's signing certificate (private key + X.509) encrypted with APP_KEY,
 * so a leaked bucket or backup does not expose a key able to sign CPE on the company's behalf.
 */
class CertificateVault
{
    public static function put(string $path, string $pemContent): void
    {
        CpeStorage::disk()->put($path, Crypt::encryptString($pemContent));
    }

    public static function get(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $stored = CpeStorage::disk()->get($path);
        if (! is_string($stored) || trim($stored) === '') {
            return null;
        }

        // Certificates uploaded before encryption was introduced are plain PEM.
        if (str_starts_with(ltrim($stored), '-----BEGIN')) {
            return $stored;
        }

        return Crypt::decryptString($stored);
    }
}
