<?php

namespace App\Modules\Contacts\Services;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Illuminate\Support\Facades\Http;

class HttpDocumentLookupAdapter implements DocumentLookupInterface
{
    public function lookup(string $docType, string $docNumber): ?LookupResultDto
    {
        if (! in_array($docType, ['1', '6'], true) || ! ctype_digit($docNumber)) {
            return null;
        }

        $expectedLength = $docType === '6' ? 11 : 8;
        if (strlen($docNumber) !== $expectedLength) {
            return null;
        }

        $baseUrl = rtrim((string) config('services.peru_api.base_url'), '/');
        $token = (string) config('services.peru_api.token');

        if ($baseUrl === '' || $token === '') {
            return null;
        }

        $encodedDoc = rawurlencode($docNumber);
        $endpoint = $docType === '6' ? "{$baseUrl}/ruc/{$encodedDoc}" : "{$baseUrl}/dni/{$encodedDoc}";
        $response = Http::timeout(4)->withToken($token)->get($endpoint);

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();
        if (! is_array($json)) {
            return null;
        }

        $name = $json['nombre_o_razon_social'] ?? $json['nombreCompleto'] ?? $json['razonSocial'] ?? null;
        if (! $name) {
            return null;
        }

        return new LookupResultDto(
            docType: $docType,
            docNumber: $docNumber,
            name: (string) $name,
            address: $json['direccion'] ?? null,
            ubigeo: $json['ubigeo'] ?? null,
            condition: $json['condicion'] ?? null,
            status: $json['estado'] ?? null,
        );
    }
}
