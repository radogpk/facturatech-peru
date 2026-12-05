<?php

namespace App\Http\Resources;

use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
class InvoiceApiResource extends JsonResource
{
    public static $wrap = 'data';

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return self::present($this->resource);
    }

    /**
     * Shared by API responses and webhook payloads.
     *
     * @return array<string, mixed>
     */
    public static function present(Invoice $invoice): array
    {
        $invoice->loadMissing([
            'customer' => fn ($query) => $query->withoutGlobalScopes(),
            'items',
        ]);

        return [
            'id' => $invoice->id,
            'external_id' => $invoice->external_id,
            'channel' => $invoice->channel,
            'doc_type' => $invoice->doc_type,
            'series' => $invoice->series,
            'number' => $invoice->number,
            'document_number' => "{$invoice->series}-{$invoice->number}",
            'issue_date' => $invoice->issue_date?->toDateString(),
            'currency' => $invoice->currency,
            'exchange_rate' => $invoice->exchange_rate,
            'payment_method' => $invoice->payment_method,
            'installments' => $invoice->installments ?? [],
            'subtotal' => $invoice->subtotal,
            'igv' => $invoice->igv,
            'total' => $invoice->total,
            'related_invoice_id' => $invoice->related_invoice_id,
            'customer' => $invoice->customer ? [
                'doc_type' => $invoice->customer->doc_type,
                'doc_number' => $invoice->customer->doc_number,
                'name' => $invoice->customer->name,
            ] : null,
            'items' => $invoice->items->map(fn ($line) => [
                'line_id' => $line->id,
                'description' => $line->description,
                'unit_code' => $line->unit_code,
                'quantity' => (float) $line->quantity,
                'unit_price' => (float) $line->unit_price,
                'igv_type' => $line->igv_type,
                'line_total' => (float) $line->line_total,
                'source_line_id' => $line->source_item_id,
            ])->values()->all(),
            'sunat' => [
                'status' => $invoice->sunat_status,
                'environment' => $invoice->sunat_env,
                'code' => $invoice->sunat_code,
                'message' => $invoice->sunat_message,
                'is_final' => in_array($invoice->sunat_status, ['accepted', 'accepted_with_obs', 'rejected', 'failed_permanent'], true),
            ],
            'hash' => $invoice->hash_cpe,
            'links' => [
                'public' => route('public.invoices.show', $invoice->public_token),
                'pdf' => route('public.invoices.pdf', $invoice->public_token),
                'ticket' => route('public.invoices.pdf', [$invoice->public_token, 'format' => 'ticket']),
                'xml' => route('public.invoices.xml', $invoice->public_token),
                'cdr' => $invoice->cdr_path ? route('public.invoices.cdr', $invoice->public_token) : null,
            ],
            'created_at' => $invoice->created_at?->toIso8601String(),
        ];
    }
}
