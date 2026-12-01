<?php

namespace App\Modules\Contacts\Services;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Illuminate\Support\Facades\Http;

class HttpDocumentLookupAdapter implements DocumentLookupInterface
{
    public function lookup(string $docType, string $docNumber): ?LookupResultDto
    {
        $baseUrl = rtrim((string) config('services.peru_api.base_url'), '/');
        $token = (string) config('services.peru_api.token');

        if ($baseUrl === '' || $token === '') {
            return null;
        }

        $endpoint = $docType === '6' ? "{$baseUrl}/ruc/{$docNumber}" : "{$baseUrl}/dni/{$docNumber}";
        $response = Http::timeout(4)->withToken($token)->get($endpoint);

        if (!$response->successful()) {
            return null;
        }

        $json = $response->json();
        $name = $json['nombre_o_razon_social'] ?? $json['nombreCompleto'] ?? $json['razonSocial'] ?? null;
        if (!$name) {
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
