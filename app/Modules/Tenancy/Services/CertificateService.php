<?php

namespace App\Modules\Tenancy\Services;

use App\Models\Company;
use App\Models\Series;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class CertificateService
{
    public function installFromPkcs12(Company $company, string $pfxBinary, string $password): CarbonImmutable
    {
        $certs = [];
        if (!@openssl_pkcs12_read($pfxBinary, $certs, $password)) {
            throw ValidationException::withMessages([
                'cdt_file' => 'No se pudo leer el certificado .pfx/.p12. Verifica la contraseña.',
            ]);
        }

        $pemContent = ($certs['pkey'] ?? '') . "\n" . ($certs['cert'] ?? '');
        if (!empty($certs['extracerts']) && is_array($certs['extracerts'])) {
            $pemContent .= "\n" . implode("\n", $certs['extracerts']);
        }

        return $this->installFromPem($company, $pemContent);
    }

    public function installFromPem(Company $company, string $pemContent): CarbonImmutable
    {
        $parsed = @openssl_x509_parse($pemContent);
        $hasKey = @openssl_pkey_get_private($pemContent) !== false;

        if (!$parsed || !$hasKey || empty($parsed['validTo_time_t'])) {
            throw ValidationException::withMessages([
                'cdt_file' => 'El certificado no contiene clave privada y certificado X.509 válidos.',
            ]);
        }

        $expiresAt = CarbonImmutable::createFromTimestamp((int) $parsed['validTo_time_t']);
        $path = "tenants/{$company->id}/cert.pem";

        Storage::disk('local')->put($path, $pemContent);
        $company->update([
            'cdt_pem_path' => $path,
            'cdt_expires_at' => $expiresAt,
        ]);

        return $expiresAt;
    }

    public function seedDefaultSeries(Company $company): void
    {
        $defaults = [
            ['doc_type' => '01', 'prefix' => 'F001'],
            ['doc_type' => '03', 'prefix' => 'B001'],
            ['doc_type' => '07', 'prefix' => 'FC01'],
            ['doc_type' => '07', 'prefix' => 'BC01'],
        ];

        foreach ($defaults as $item) {
            Series::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'prefix' => $item['prefix']],
                ['doc_type' => $item['doc_type'], 'current_number' => 0, 'is_active' => true]
            );
        }
    }
}
