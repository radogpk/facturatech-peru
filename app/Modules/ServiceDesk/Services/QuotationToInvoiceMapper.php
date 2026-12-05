<?php

namespace App\Modules\ServiceDesk\Services;

use App\Models\Quotation;

class QuotationToInvoiceMapper
{
    public function fromQuotation(Quotation $quotation, string $docType): array
    {
        $quotation->loadMissing(['customer', 'items']);

        return [
            'doc_type' => $docType,
            'currency' => $quotation->currency ?? 'PEN',
            'customer_id' => $quotation->customer_id,
            'quotation_id' => $quotation->id,
            'service_order_id' => $quotation->service_order_id,
            'items' => $quotation->items->map(fn ($item) => [
                'item_id' => $item->item_id,
                'unit_code' => $item->unit_code,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'igv_type' => $item->igv_type,
                'is_detraction_eligible' => $item->is_detraction_eligible,
                'detraction_code' => $item->detraction_code,
            ])->all(),
        ];
    }
}
