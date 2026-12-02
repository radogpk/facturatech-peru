<?php

namespace App\Modules\DocumentDelivery\Services;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class InvoicePdfGenerator
{
    public function render(Invoice $invoice): string
    {
        $invoice->loadMissing([
            'company',
            'customer' => fn ($query) => $query->withoutGlobalScopes(),
            'items',
            'relatedInvoice' => fn ($query) => $query->withoutGlobalScopes(),
        ]);

        $qrSvgDataUri = (new QRCode(new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel' => EccLevel::M,
            'outputBase64' => true,
        ])))->render($invoice->qr_payload);

        return Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'qrDataUri' => $qrSvgDataUri,
        ])->setPaper('a4')->output();
    }
}
