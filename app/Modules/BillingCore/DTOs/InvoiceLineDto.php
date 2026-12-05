<?php

namespace App\Modules\BillingCore\DTOs;

readonly class InvoiceLineDto
{
    public function __construct(
        public ?int $itemId,
        public string $unitCode,
        public string $description,
        public float $quantity,
        public float $unitPrice,
        public string $igvType,
        public bool $isDetractionEligible = false,
        public ?string $detractionCode = null,
        public ?int $sourceItemId = null,
    ) {}
}
