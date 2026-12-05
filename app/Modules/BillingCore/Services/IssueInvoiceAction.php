<?php

namespace App\Modules\BillingCore\Services;

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Series;
use App\Models\ServiceOrder;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Support\CpeStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IssueInvoiceAction
{
    /** Credit notes in these statuses never reached SUNAT as valid, so another one may be issued. */
    public const VOID_STATUSES = ['rejected', 'failed_permanent'];

    public function __construct(
        private TaxCalculator $calculator,
        private SunatGatewayInterface $gateway,
    ) {}

    /** Issues a credit note that reverses every line of the original document. */
    public function issueFullCreditNote(
        Company $company,
        Invoice $original,
        string $reasonCode,
        string $reasonDesc,
        ?string $externalId = null,
        string $channel = 'web',
    ): Invoice {
        $original->loadMissing('items');

        $lines = $original->items->map(fn ($item) => new InvoiceLineDto(
            itemId: $item->item_id,
            unitCode: $item->unit_code,
            description: $item->description,
            quantity: (float) $item->quantity,
            unitPrice: (float) $item->unit_price,
            igvType: $item->igv_type,
            isDetractionEligible: (bool) $item->is_detraction_eligible,
            detractionCode: $item->detraction_code,
        ))->all();

        return $this->execute($company, new InvoiceInputDto(
            docType: '07',
            customerId: $original->customer_id,
            items: $lines,
            relatedInvoiceId: $original->id,
            creditNoteReasonCode: $reasonCode,
            creditNoteReasonDesc: $reasonDesc,
            externalId: $externalId,
            channel: $channel,
        ));
    }

    public function execute(Company $company, InvoiceInputDto $input): Invoice
    {
        $customer = Customer::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->findOrFail($input->customerId);

        if ($input->docType === '01' && $customer->doc_type !== '6') {
            throw ValidationException::withMessages(['customer_id' => 'La Factura requiere un cliente con RUC (tipo 6).']);
        }

        $calc = $this->calculator->calculate($input->docType, $input->items, $company->cta_detraccion);

        if ($input->docType === '03' && $calc->total > 700.00 && $customer->doc_type === '0') {
            throw ValidationException::withMessages(['customer_id' => 'Para Boletas mayores a S/ 700.00 el cliente debe tener DNI, RUC u otro documento.']);
        }

        if ($calc->operationType === '1001' && empty($company->cta_detraccion)) {
            throw ValidationException::withMessages(['cta_detraccion' => 'Configura tu cuenta de detracciones del Banco de la Nación antes de emitir facturas sujetas a detracción.']);
        }

        if ($input->quotationId !== null) {
            $quotationExists = Quotation::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('id', $input->quotationId)
                ->exists();

            if (! $quotationExists) {
                throw ValidationException::withMessages([
                    'quotation_id' => 'La cotización seleccionada no pertenece a la empresa.',
                ]);
            }
        }

        if ($input->serviceOrderId !== null) {
            $serviceOrderExists = ServiceOrder::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('id', $input->serviceOrderId)
                ->exists();

            if (! $serviceOrderExists) {
                throw ValidationException::withMessages([
                    'service_order_id' => 'La orden de servicio seleccionada no pertenece a la empresa.',
                ]);
            }
        }

        $itemIds = array_values(array_unique(array_filter(
            array_map(fn ($line) => $line->itemId, $input->items),
            fn ($id) => $id !== null,
        )));

        if ($itemIds !== []) {
            $ownedCount = Item::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereIn('id', $itemIds)
                ->count();

            if ($ownedCount !== count($itemIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Uno o más ítems seleccionados no pertenecen a la empresa.',
                ]);
            }
        }

        $relatedInvoice = null;
        $targetSeriesPrefix = match ($input->docType) {
            '01' => 'F001',
            '03' => 'B001',
            '07' => null,
            default => throw ValidationException::withMessages(['doc_type' => 'Tipo de comprobante no soportado.']),
        };

        if ($input->docType === '07') {
            $relatedInvoice = Invoice::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->findOrFail($input->relatedInvoiceId);

            if (! in_array($relatedInvoice->doc_type, ['01', '03'], true)) {
                throw ValidationException::withMessages([
                    'related_invoice_id' => 'No puedes emitir una Nota de Crédito sobre otra Nota de Crédito.',
                ]);
            }

            if (! in_array($relatedInvoice->sunat_status, ['accepted', 'accepted_with_obs'], true)) {
                throw ValidationException::withMessages([
                    'related_invoice_id' => 'Solo puedes emitir Nota de Crédito cuando SUNAT haya aceptado el comprobante original.',
                ]);
            }

            $targetSeriesPrefix = $relatedInvoice->doc_type === '01' ? 'FC01' : 'BC01';
        }

        $invoice = DB::transaction(function () use ($company, $customer, $input, $calc, $relatedInvoice, $targetSeriesPrefix) {
            if ($relatedInvoice !== null) {
                // Lock the original document so two concurrent requests cannot both pass the duplicate check.
                Invoice::withoutGlobalScopes()->whereKey($relatedInvoice->id)->lockForUpdate()->first();

                $activeCreditNote = Invoice::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('doc_type', '07')
                    ->where('related_invoice_id', $relatedInvoice->id)
                    ->whereNotIn('sunat_status', self::VOID_STATUSES)
                    ->first();

                if ($activeCreditNote !== null) {
                    throw ValidationException::withMessages([
                        'related_invoice_id' => "El comprobante ya tiene la Nota de Crédito {$activeCreditNote->series}-{$activeCreditNote->number}.",
                    ]);
                }
            }

            $series = Series::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('prefix', $targetSeriesPrefix)
                ->where('is_active', true)
                ->lockForUpdate()
                ->firstOrFail();

            $nextNumber = $series->current_number + 1;
            $series->update(['current_number' => $nextNumber]);

            $now = now();
            $issueDate = $now->toDateString();
            $deadlineDays = ($input->docType === '03' || ($relatedInvoice && $relatedInvoice->doc_type === '03')) ? 7 : 3;
            $deadlineAt = $now->copy()->addDays($deadlineDays)->endOfDay();

            $buildResult = $this->gateway->buildAndSign($company, [
                'doc_type' => $input->docType,
                'series' => $series->prefix,
                'number' => $nextNumber,
                'issue_date' => $issueDate,
                'operation_type' => $calc->operationType,
                'subtotal' => $calc->subtotal,
                'igv' => $calc->igv,
                'total' => $calc->total,
                'detraction' => $calc->operationType === '1001' ? [
                    'code' => $calc->detractionCode,
                    'percent' => $calc->detractionPercent,
                    'amount' => $calc->detractionAmount,
                    'account' => $calc->detractionAccount,
                ] : null,
                'related_doc_type' => $relatedInvoice?->doc_type,
                'related_series_number' => $relatedInvoice ? "{$relatedInvoice->series}-{$relatedInvoice->number}" : null,
                'credit_note_reason_code' => $input->creditNoteReasonCode,
                'credit_note_reason_desc' => $input->creditNoteReasonDesc,
                'customer' => [
                    'doc_type' => $customer->doc_type,
                    'doc_number' => $customer->doc_number,
                    'name' => $customer->name,
                ],
                'items' => $calc->computedLines,
            ]);

            $xmlPath = sprintf(
                'cpe/%d/%s/%s/%s-%s-%s-%d.xml',
                $company->id,
                $now->format('Y'),
                $now->format('m'),
                $company->ruc,
                $input->docType,
                $series->prefix,
                $nextNumber
            );
            CpeStorage::disk()->put($xmlPath, $buildResult->xmlContent);

            $invoice = Invoice::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'external_id' => $input->externalId,
                'channel' => $input->channel,
                'customer_id' => $customer->id,
                'quotation_id' => $input->quotationId,
                'service_order_id' => $input->serviceOrderId,
                'doc_type' => $input->docType,
                'series' => $series->prefix,
                'number' => $nextNumber,
                'issue_date' => $issueDate,
                'issued_at' => $now,
                'sunat_deadline_at' => $deadlineAt,
                'currency' => 'PEN',
                'operation_type' => $calc->operationType,
                'detraction_code' => $calc->detractionCode,
                'detraction_percent' => $calc->detractionPercent,
                'detraction_amount' => $calc->detractionAmount,
                'detraction_account' => $calc->detractionAccount,
                'related_invoice_id' => $relatedInvoice?->id,
                'credit_note_reason_code' => $input->creditNoteReasonCode,
                'credit_note_reason_desc' => $input->creditNoteReasonDesc,
                'subtotal' => $calc->subtotal,
                'igv' => $calc->igv,
                'total' => $calc->total,
                'hash_cpe' => $buildResult->hashCpe,
                'qr_payload' => $buildResult->qrPayload,
                'xml_path' => $xmlPath,
                'sunat_status' => 'pending_send',
                'next_retry_at' => $now,
                'public_token' => Str::random(48),
            ]);

            $invoice->items()->createMany($calc->computedLines);

            if ($input->quotationId) {
                Quotation::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('id', $input->quotationId)
                    ->update(['status' => 'invoiced']);
            }

            return $invoice;
        });

        SendInvoiceToSunatJob::dispatch($invoice->id);

        return $invoice;
    }
}
