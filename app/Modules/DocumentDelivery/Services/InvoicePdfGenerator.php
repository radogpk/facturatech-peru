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
    public const FORMATS = ['a4', 'ticket'];

    /** 80 mm thermal paper, in points. */
    private const TICKET_WIDTH = 226.77;

    /** @param 'a4'|'ticket' $format */
    public function render(Invoice $invoice, string $format = 'a4'): string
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

        $data = ['invoice' => $invoice, 'qrDataUri' => $qrSvgDataUri];

        if ($format === 'ticket') {
            // Thermal rolls have no fixed length: size the page to the content so nothing is cut or wasted.
            $lines = $invoice->items->sum(fn ($item) => 2 + intdiv(mb_strlen((string) $item->description), 34));
            $height = 420 + $lines * 11 + ($invoice->doc_type === '07' ? 40 : 0) + ($invoice->operation_type === '1001' ? 40 : 0) + ($invoice->sunat_env !== 'prod' ? 20 : 0)
                + ($invoice->currency !== 'PEN' ? 12 : 0) + ($invoice->payment_method === 'credito' ? 30 + count($invoice->installments ?? []) * 11 : 0);

            return Pdf::loadView('pdf.ticket', $data)->setPaper([0, 0, self::TICKET_WIDTH, $height])->output();
        }

        return Pdf::loadView('pdf.invoice', $data)->setPaper('a4')->output();
    }
}
