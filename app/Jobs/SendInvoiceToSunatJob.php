<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Notifications\InvoiceNeedsAttention;
use App\Notifications\InvoiceSentToCustomer;
use App\Support\CpeStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

class SendInvoiceToSunatJob implements ShouldQueue
{
    use Queueable;

    private const BACKOFF_MINUTES = [1, 5, 15, 60, 180, 360];

    public function __construct(public int $invoiceId) {}

    public function handle(SunatGatewayInterface $gateway): void
    {
        $invoice = Invoice::withoutGlobalScopes()->with('company')->find($this->invoiceId);
        if (! $invoice || in_array($invoice->sunat_status, ['accepted', 'accepted_with_obs', 'rejected', 'failed_permanent', 'sending', 'recovering_cdr'], true)) {
            return;
        }

        if ($invoice->sunat_status === 'pending_cdr_recovery') {
            $claimed = Invoice::withoutGlobalScopes()
                ->where('id', $invoice->id)
                ->where('sunat_status', 'pending_cdr_recovery')
                ->update(['sunat_status' => 'recovering_cdr', 'updated_at' => now()]);

            if ($claimed === 0) {
                return;
            }

            // Sync in-memory attribute with the atomic DB claim so transitioning back to pending_cdr_recovery is persisted.
            $invoice->sunat_status = 'recovering_cdr';
            $invoice->syncOriginalAttribute('sunat_status');

            $result = $gateway->consultCdr($invoice->company, $invoice->doc_type, $invoice->series, $invoice->number);
            $this->applyOutcome($invoice, $result, isCdrRecovery: true);

            return;
        }

        $claimed = Invoice::withoutGlobalScopes()
            ->where('id', $invoice->id)
            ->where('sunat_status', 'pending_send')
            ->update(['sunat_status' => 'sending', 'updated_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        // Sync in-memory attribute with the atomic DB claim so transitioning back to pending_send is persisted.
        $invoice->sunat_status = 'sending';
        $invoice->syncOriginalAttribute('sunat_status');

        $xmlContent = CpeStorage::disk()->get($invoice->xml_path);
        if (! is_string($xmlContent)) {
            $this->applyOutcome(
                $invoice,
                new SunatSendResult(SunatSendOutcome::TransientFailure, 'XML_MISSING', 'No se encontró el archivo XML firmado en almacenamiento.'),
                isCdrRecovery: false,
            );

            return;
        }

        $baseName = pathinfo($invoice->xml_path, PATHINFO_FILENAME);
        $result = $gateway->sendSignedXml($invoice->company, $baseName, $xmlContent);

        if ($result->outcome === SunatSendOutcome::AlreadyExists1033) {
            $invoice->update([
                'sunat_status' => 'recovering_cdr',
                'sunat_code' => '1033',
                'sunat_message' => $result->message,
            ]);
            $cdrResult = $gateway->consultCdr($invoice->company, $invoice->doc_type, $invoice->series, $invoice->number);
            $this->applyOutcome($invoice, $cdrResult, isCdrRecovery: true);

            return;
        }

        $this->applyOutcome($invoice, $result, isCdrRecovery: false);
    }

    private function applyOutcome(Invoice $invoice, SunatSendResult $result, bool $isCdrRecovery): void
    {
        if (in_array($result->outcome, [SunatSendOutcome::Accepted, SunatSendOutcome::AcceptedWithObs], true)) {
            $cdrPath = null;
            if ($result->cdrZip !== null) {
                $cdrPath = sprintf(
                    'cpe/%d/%s/%s/R-%s-%s-%s-%d.zip',
                    $invoice->company_id,
                    $invoice->issued_at->format('Y'),
                    $invoice->issued_at->format('m'),
                    $invoice->company->ruc,
                    $invoice->doc_type,
                    $invoice->series,
                    $invoice->number
                );
                CpeStorage::disk()->put($cdrPath, $result->cdrZip);
            }

            $invoice->update([
                'sunat_status' => $result->outcome->value,
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'cdr_path' => $cdrPath,
                'next_retry_at' => null,
            ]);
            $this->notifyIntegration($invoice);
            $this->emailCustomer($invoice);

            return;
        }

        if ($result->outcome === SunatSendOutcome::Rejected) {
            $invoice->update([
                'sunat_status' => 'rejected',
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'next_retry_at' => null,
            ]);
            $this->notifyIntegration($invoice);

            return;
        }

        $nextRetryCount = $invoice->retry_count + 1;
        if (now()->gte($invoice->sunat_deadline_at)) {
            $invoice->update([
                'sunat_status' => 'failed_permanent',
                'sunat_code' => $result->code,
                'sunat_message' => $result->message,
                'retry_count' => $nextRetryCount,
                'next_retry_at' => null,
            ]);
            $this->notifyIntegration($invoice);

            return;
        }

        $minutes = self::BACKOFF_MINUTES[min($nextRetryCount - 1, count(self::BACKOFF_MINUTES) - 1)];
        $invoice->update([
            'sunat_status' => $isCdrRecovery ? 'pending_cdr_recovery' : 'pending_send',
            'sunat_code' => $result->code,
            'sunat_message' => $result->message,
            'retry_count' => $nextRetryCount,
            'next_retry_at' => now()->addMinutes($minutes),
        ]);
    }

    private function notifyIntegration(Invoice $invoice): void
    {
        if (! empty($invoice->company?->webhook_url)) {
            DeliverInvoiceWebhookJob::dispatch($invoice->id);
        }

        if (in_array($invoice->sunat_status, ['rejected', 'failed_permanent'], true)) {
            $admins = $invoice->company?->admins()->get() ?? collect();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new InvoiceNeedsAttention($invoice));
            }
        }
    }

    /** Only customers who left an email; never the anonymous "CLIENTES VARIOS". */
    private function emailCustomer(Invoice $invoice): void
    {
        $customer = $invoice->customer()->withoutGlobalScopes()->first();
        $email = $customer?->email;

        if ($customer === null || $customer->doc_type === '0' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        Notification::route('mail', $email)->notify(new InvoiceSentToCustomer($invoice));
    }
}
