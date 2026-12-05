<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Quotation;
use App\Modules\DocumentDelivery\Services\InvoicePdfGenerator;
use App\Modules\DocumentDelivery\Services\QuotationPdfGenerator;
use App\Support\CpeStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PublicDocumentController extends Controller
{
    public function showInvoice(string $token): Response
    {
        $invoice = Invoice::withoutGlobalScopes()
            ->with([
                'company',
                'customer' => fn ($query) => $query->withoutGlobalScopes(),
                'items',
                'relatedInvoice' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->where('public_token', $token)
            ->firstOrFail();

        return Inertia::render('Public/InvoiceView', [
            'invoice' => [
                'id' => $invoice->id,
                'doc_type' => $invoice->doc_type,
                'series' => $invoice->series,
                'number' => $invoice->number,
                'issue_date' => $invoice->issue_date?->toDateString(),
                'issued_at' => $invoice->issued_at?->toIso8601String(),
                'currency' => $invoice->currency,
                'exchange_rate' => $invoice->exchange_rate,
                'payment_method' => $invoice->payment_method,
                'installments' => $invoice->installments,
                'operation_type' => $invoice->operation_type,
                'detraction_code' => $invoice->detraction_code,
                'detraction_percent' => $invoice->detraction_percent,
                'detraction_amount' => $invoice->detraction_amount,
                'detraction_account' => $invoice->detraction_account,
                'credit_note_reason_code' => $invoice->credit_note_reason_code,
                'credit_note_reason_desc' => $invoice->credit_note_reason_desc,
                'subtotal' => $invoice->subtotal,
                'igv' => $invoice->igv,
                'total' => $invoice->total,
                'hash_cpe' => $invoice->hash_cpe,
                'sunat_status' => $invoice->sunat_status,
                'sunat_env' => $invoice->sunat_env,
                'sunat_code' => $invoice->sunat_code,
                'sunat_message' => $invoice->sunat_message,
                'public_token' => $invoice->public_token,
                'company' => [
                    'ruc' => $invoice->company->ruc,
                    'razon_social' => $invoice->company->razon_social,
                    'nombre_comercial' => $invoice->company->nombre_comercial,
                    'direccion' => $invoice->company->direccion,
                ],
                'customer' => [
                    'doc_type' => $invoice->customer->doc_type,
                    'doc_number' => $invoice->customer->doc_number,
                    'name' => $invoice->customer->name,
                    'address' => $invoice->customer->address,
                ],
                'related_invoice' => $invoice->relatedInvoice ? [
                    'doc_type' => $invoice->relatedInvoice->doc_type,
                    'series' => $invoice->relatedInvoice->series,
                    'number' => $invoice->relatedInvoice->number,
                ] : null,
                'items' => $invoice->items->map(fn ($item) => [
                    'id' => $item->id,
                    'unit_code' => $item->unit_code,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_value' => $item->unit_value,
                    'unit_price' => $item->unit_price,
                    'igv_type' => $item->igv_type,
                    'igv_amount' => $item->igv_amount,
                    'line_total' => $item->line_total,
                ])->values()->all(),
            ],
            'cdrReady' => ! empty($invoice->cdr_path) && CpeStorage::disk()->exists($invoice->cdr_path),
        ]);
    }

    public function downloadInvoicePdf(Request $request, string $token, InvoicePdfGenerator $pdf): HttpResponse
    {
        $format = in_array($request->query('format'), InvoicePdfGenerator::FORMATS, true) ? $request->query('format') : 'a4';

        $invoice = Invoice::withoutGlobalScopes()
            ->with([
                'company',
                'customer' => fn ($query) => $query->withoutGlobalScopes(),
                'items',
                'relatedInvoice' => fn ($query) => $query->withoutGlobalScopes(),
            ])
            ->where('public_token', $token)
            ->firstOrFail();

        $suffix = $format === 'ticket' ? '-ticket' : '';
        $filename = "{$invoice->company->ruc}-{$invoice->series}-{$invoice->number}{$suffix}.pdf";

        return response($pdf->render($invoice, $format), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }

    public function downloadInvoiceXml(string $token): StreamedResponse
    {
        $invoice = Invoice::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        abort_unless(! empty($invoice->xml_path) && CpeStorage::disk()->exists($invoice->xml_path), 404);

        return CpeStorage::disk()->download($invoice->xml_path);
    }

    public function downloadInvoiceCdr(string $token): StreamedResponse
    {
        $invoice = Invoice::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
        abort_unless(! empty($invoice->cdr_path) && CpeStorage::disk()->exists($invoice->cdr_path), 404);

        return CpeStorage::disk()->download($invoice->cdr_path);
    }

    public function downloadQuotationPdf(string $token, QuotationPdfGenerator $pdf): HttpResponse
    {
        $quotation = Quotation::withoutGlobalScopes()
            ->with([
                'company',
                'customer' => fn ($query) => $query->withoutGlobalScopes(),
                'items',
            ])
            ->where('public_token', $token)
            ->firstOrFail();

        return response($pdf->render($quotation), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$quotation->code}.pdf\"",
        ]);
    }
}
