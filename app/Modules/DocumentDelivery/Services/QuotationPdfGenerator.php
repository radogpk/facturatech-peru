<?php

namespace App\Modules\DocumentDelivery\Services;

use App\Models\Quotation;
use Barryvdh\DomPDF\Facade\Pdf;

class QuotationPdfGenerator
{
    public function render(Quotation $quotation): string
    {
        $quotation->loadMissing([
            'company',
            'customer' => fn ($query) => $query->withoutGlobalScopes(),
            'items',
        ]);

        return Pdf::loadView('pdf.quotation', [
            'quotation' => $quotation,
        ])->setPaper('a4')->output();
    }
}
