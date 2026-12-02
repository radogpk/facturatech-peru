<?php

namespace App\Modules\Contacts\Services;

use App\Models\RucDniCache;
use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\DTOs\LookupResultDto;
use Throwable;

class CachedDocumentLookupService
{
    public function __construct(private DocumentLookupInterface $adapter) {}

    /**
     * @return array{found: bool, manual_fallback: bool, data: ?LookupResultDto}
     */
    public function findOrFetch(string $docType, string $docNumber): array
    {
        $cached = RucDniCache::where('doc_type', $docType)
            ->where('doc_number', $docNumber)
            ->first();

        if ($cached && $cached->fetched_at?->gt(now()->subDays(30))) {
            return [
                'found' => true,
                'manual_fallback' => false,
                'data' => $this->toDto($cached),
            ];
        }

        try {
            $result = $this->adapter->lookup($docType, $docNumber);
            if (! $result) {
                return ['found' => false, 'manual_fallback' => true, 'data' => null];
            }

            RucDniCache::updateOrCreate(
                ['doc_type' => $docType, 'doc_number' => $docNumber],
                [
                    'name' => $result->name,
                    'address' => $result->address,
                    'ubigeo' => $result->ubigeo,
                    'condition' => $result->condition,
                    'status' => $result->status,
                    'fetched_at' => now(),
                ]
            );

            return ['found' => true, 'manual_fallback' => false, 'data' => $result];
        } catch (Throwable) {
            if ($cached) {
                return [
                    'found' => true,
                    'manual_fallback' => false,
                    'data' => $this->toDto($cached),
                ];
            }

            return ['found' => false, 'manual_fallback' => true, 'data' => null];
        }
    }

    private function toDto(RucDniCache $cached): LookupResultDto
    {
        return new LookupResultDto(
            $cached->doc_type,
            $cached->doc_number,
            $cached->name,
            $cached->address,
            $cached->ubigeo,
            $cached->condition,
            $cached->status,
        );
    }
}
