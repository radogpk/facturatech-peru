<?php

namespace App\Modules\BillingCore\Services;

use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\DTOs\TaxCalculationResult;

class TaxCalculator
{
    /** @param InvoiceLineDto[] $lines */
    public function calculate(string $docType, array $lines, ?string $ctaDetraccion): TaxCalculationResult
    {
        $subtotal = 0.0;
        $igv = 0.0;
        $total = 0.0;
        $hasDetractionEligible = false;
        $detractionCode = '020';
        $computedLines = [];

        foreach ($lines as $line) {
            $lineTotal = round($line->quantity * $line->unitPrice, 2, PHP_ROUND_HALF_UP);
            if ($line->igvType === '10') {
                $lineBase = round($lineTotal / 1.18, 2, PHP_ROUND_HALF_UP);
                $lineIgv = round($lineTotal - $lineBase, 2, PHP_ROUND_HALF_UP);
                $unitValue = round($line->unitPrice / 1.18, 4, PHP_ROUND_HALF_UP);
            } else {
                $lineBase = $lineTotal;
                $lineIgv = 0.00;
                $unitValue = round($line->unitPrice, 4, PHP_ROUND_HALF_UP);
            }

            $subtotal = round($subtotal + $lineBase, 2, PHP_ROUND_HALF_UP);
            $igv = round($igv + $lineIgv, 2, PHP_ROUND_HALF_UP);
            $total = round($total + $lineTotal, 2, PHP_ROUND_HALF_UP);

            if ($line->isDetractionEligible) {
                $hasDetractionEligible = true;
                $detractionCode = $line->detractionCode ?: '020';
            }

            $computedLines[] = [
                'item_id' => $line->itemId,
                'unit_code' => $line->unitCode,
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_value' => $unitValue,
                'unit_price' => $line->unitPrice,
                'igv_type' => $line->igvType,
                'igv_amount' => $lineIgv,
                'line_total' => $lineTotal,
                'is_detraction_eligible' => $line->isDetractionEligible,
                'detraction_code' => $line->detractionCode,
                'source_item_id' => $line->sourceItemId,
            ];
        }

        $appliesDetraction = $docType === '01' && $hasDetractionEligible && $total > 700.00;

        return new TaxCalculationResult(
            subtotal: $subtotal,
            igv: $igv,
            total: $total,
            operationType: $appliesDetraction ? '1001' : '0101',
            detractionCode: $appliesDetraction ? $detractionCode : null,
            detractionPercent: $appliesDetraction ? 12.00 : null,
            detractionAmount: $appliesDetraction ? round($total * 0.12, 2, PHP_ROUND_HALF_UP) : null,
            detractionAccount: $appliesDetraction ? $ctaDetraccion : null,
            computedLines: $computedLines,
        );
    }
}
