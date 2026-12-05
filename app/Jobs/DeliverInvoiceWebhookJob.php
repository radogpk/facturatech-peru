<?php

namespace App\Jobs;

use App\Http\Resources\InvoiceApiResource;
use App\Models\Invoice;
use App\Support\PublicUrlGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Notifies the company's integration (e.g. the delivery app) that a CPE reached a final SUNAT status.
 *
 * Signature header: "X-FacturaTech-Signature: t=<unix>,v1=<hex hmac_sha256(secret, "<unix>.<raw body>")>".
 */
class DeliverInvoiceWebhookJob implements ShouldQueue
{
    use Queueable;

    public const EVENTS = [
        'accepted' => 'invoice.accepted',
        'accepted_with_obs' => 'invoice.accepted',
        'rejected' => 'invoice.rejected',
        'failed_permanent' => 'invoice.failed',
    ];

    /** Takes precedence over the worker's --tries=1. */
    public int $tries = 6;

    public int $timeout = 30;

    public function __construct(public int $invoiceId) {}

    /** @return int[] */
    public function backoff(): array
    {
        return [10, 60, 300, 900, 3600];
    }

    public function handle(): void
    {
        $invoice = Invoice::withoutGlobalScopes()->with('company')->find($this->invoiceId);
        $company = $invoice?->company;
        $event = $invoice ? (self::EVENTS[$invoice->sunat_status] ?? null) : null;

        if ($event === null || empty($company->webhook_url) || empty($company->webhook_secret_enc)) {
            return;
        }

        // Checked again at delivery time: the domain may now point to an internal address.
        $ip = PublicUrlGuard::resolvePublicIp($company->webhook_url);
        if ($ip === null) {
            throw new RuntimeException("El webhook {$company->webhook_url} no resuelve a una dirección pública; no se envió.");
        }

        $body = json_encode([
            'event' => $event,
            'sent_at' => now()->toIso8601String(),
            'data' => InvoiceApiResource::present($invoice),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $company->webhook_secret_enc);

        $response = Http::timeout(10)
            ->withoutRedirecting()
            ->withOptions(['curl' => PublicUrlGuard::pinOption($company->webhook_url, $ip)])
            ->withHeaders([
                'X-FacturaTech-Event' => $event,
                'X-FacturaTech-Signature' => "t={$timestamp},v1={$signature}",
                'User-Agent' => 'FacturaTech-Webhooks/1.0',
            ])
            ->withBody($body, 'application/json')
            ->post($company->webhook_url);

        if (! $response->successful()) {
            throw new RuntimeException("Webhook respondió HTTP {$response->status()} para el comprobante {$invoice->id}.");
        }
    }
}
