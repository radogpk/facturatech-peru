<?php

namespace App\Modules\BillingCore\DTOs;

readonly class TaxCalculationResult
{
    public function __construct(
        public float $subtotal,
        public float $igv,
        public float $total,
        public string $operationType,
        public ?string $detractionCode,
        public ?float $detractionPercent,
        public ?float $detractionAmount,
        public ?string $detractionAccount,
        public array $computedLines,
    ) {}
}
