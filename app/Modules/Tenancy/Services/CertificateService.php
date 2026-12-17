<?php

namespace App\Modules\Tenancy\Services;

use App\Models\Company;
use App\Models\Customer;
use App\Models\Series;
use App\Support\CertificateVault;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

class CertificateService
{
    public function installFromPkcs12(Company $company, string $pfxBinary, string $password): CarbonImmutable
    {
        while (openssl_error_string() !== false) {
        }

        $certs = [];
        if (! @openssl_pkcs12_read($pfxBinary, $certs, $password)) {
            $errors = [];
            while (($err = openssl_error_string()) !== false) {
                $errors[] = $err;
            }

            throw ValidationException::withMessages([
                'cdt_file' => $this->pkcs12ErrorMessage(implode(' | ', $errors)),
            ]);
        }

        $pemContent = ($certs['pkey'] ?? '')."\n".($certs['cert'] ?? '');
        if (! empty($certs['extracerts']) && is_array($certs['extracerts'])) {
            $pemContent .= "\n".implode("\n", $certs['extracerts']);
        }

        return $this->installFromPem($company, $pemContent);
    }

    public function pkcs12ErrorMessage(string $opensslErrors): string
    {
        $lower = strtolower($opensslErrors);
        $unsupportedPatterns = ['unsupported', '0308010c', 'rc2', 'algorithm', 'fetch failed', 'provider'];

        foreach ($unsupportedPatterns as $pattern) {
            if (str_contains($lower, $pattern)) {
                return 'El certificado .pfx/.p12 usa un algoritmo antiguo no soportado por OpenSSL. Súbelo en formato .pem convirtiéndolo con: openssl pkcs12 -legacy -in cert.pfx -nodes -out cert.pem';
            }
        }

        return 'No se pudo leer el certificado .pfx/.p12. Verifica la contraseña.';
    }

    public function installFromPem(Company $company, string $pemContent): CarbonImmutable
    {
        $cert = @openssl_x509_read($pemContent);
        $parsed = $cert ? @openssl_x509_parse($cert) : false;
        $privateKey = @openssl_pkey_get_private($pemContent);

        if (! $cert || ! $parsed || $privateKey === false || empty($parsed['validTo_time_t'])) {
            throw ValidationException::withMessages([
                'cdt_file' => 'El certificado no contiene clave privada y certificado X.509 válidos.',
            ]);
        }

        if (! @openssl_x509_check_private_key($cert, $privateKey)) {
            throw ValidationException::withMessages([
                'cdt_file' => 'La clave privada no corresponde al certificado X.509 proporcionado.',
            ]);
        }

        $expiresAt = CarbonImmutable::createFromTimestamp((int) $parsed['validTo_time_t']);
        $path = "tenants/{$company->id}/cert.pem.enc";

        CertificateVault::put($path, $pemContent);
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

    public function seedDefaultCustomer(Company $company): void
    {
        Customer::withoutGlobalScopes()->firstOrCreate(
            [
                'company_id' => $company->id,
                'doc_type' => '0',
                'doc_number' => '00000000',
            ],
            [
                'name' => 'CLIENTES VARIOS',
            ]
        );
    }
}
