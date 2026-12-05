<?php

namespace App\Modules\BillingCore\Services;

use App\Models\Company;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Monthly sales listing for the company's accountant (similar to the Registro de Ventas columns).
 * Credit notes are reported with negative amounts so totals net out.
 */
class SalesReport
{
    public const VALID_STATUSES = ['accepted', 'accepted_with_obs'];

    public const HEADERS = [
        'Fecha emisión', 'Tipo CP', 'Serie', 'Número', 'Tipo doc. cliente', 'Nº doc. cliente', 'Cliente',
        'Op. gravada', 'Op. exonerada', 'Op. inafecta', 'IGV', 'Total', 'Moneda',
        'Doc. modificado', 'Motivo NC', 'Estado SUNAT', 'Código SUNAT', 'Canal',
        // Added at the end so spreadsheets built on the earlier columns keep working.
        'Tipo de cambio', 'Total en S/', 'Forma de pago',
    ];

    public function __construct(private Company $company, private CarbonImmutable $month) {}

    public static function forMonth(Company $company, string $yearMonth): self
    {
        return new self($company, CarbonImmutable::createFromFormat('!Y-m', $yearMonth)->startOfMonth());
    }

    /** @return Collection<int, Invoice> */
    public function invoices(): Collection
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('sunat_env', $this->company->sunat_env)
            ->whereBetween('issue_date', [$this->month->toDateString(), $this->month->endOfMonth()->toDateString()])
            ->with([
                'customer' => fn ($q) => $q->withoutGlobalScopes(),
                'relatedInvoice' => fn ($q) => $q->withoutGlobalScopes(),
                'items',
            ])
            ->orderBy('issue_date')
            ->orderBy('series')
            ->orderBy('number')
            ->get();
    }

    /** @return list<array<int, string|float|int|null>> */
    public function rows(): array
    {
        return $this->invoices()->map(function (Invoice $invoice) {
            $sign = $invoice->doc_type === '07' ? -1 : 1;
            $bases = ['10' => 0.0, '20' => 0.0, '30' => 0.0];
            foreach ($invoice->items as $line) {
                $bases[$line->igv_type] = ($bases[$line->igv_type] ?? 0.0) + (float) $line->line_total - (float) $line->igv_amount;
            }

            return [
                $invoice->issue_date?->toDateString(),
                $invoice->doc_type,
                $invoice->series,
                $invoice->number,
                $invoice->customer?->doc_type,
                $invoice->customer?->doc_number,
                $invoice->customer?->name,
                round($sign * $bases['10'], 2),
                round($sign * $bases['20'], 2),
                round($sign * $bases['30'], 2),
                round($sign * (float) $invoice->igv, 2),
                round($sign * (float) $invoice->total, 2),
                $invoice->currency,
                $invoice->relatedInvoice ? "{$invoice->relatedInvoice->doc_type}-{$invoice->relatedInvoice->series}-{$invoice->relatedInvoice->number}" : null,
                $invoice->credit_note_reason_code,
                $invoice->sunat_status,
                $invoice->sunat_code,
                $invoice->channel,
                $invoice->currency === 'PEN' ? null : $invoice->exchange_rate,
                round($sign * $invoice->inSoles($invoice->total), 2),
                $invoice->doc_type === '07' ? null : $invoice->payment_method,
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $invoices = $this->invoices();
        $valid = $invoices->whereIn('sunat_status', self::VALID_STATUSES);

        // Totals are in soles: documents in dollars count at their own exchange rate.
        $byType = function (string $docType) use ($valid) {
            $documents = $valid->where('doc_type', $docType);

            return [
                'count' => $documents->count(),
                'subtotal' => round($documents->sum(fn (Invoice $invoice) => $invoice->inSoles($invoice->subtotal)), 2),
                'igv' => round($documents->sum(fn (Invoice $invoice) => $invoice->inSoles($invoice->igv)), 2),
                'total' => round($documents->sum(fn (Invoice $invoice) => $invoice->inSoles($invoice->total)), 2),
            ];
        };

        $facturas = $byType('01');
        $boletas = $byType('03');
        $notas = $byType('07');

        return [
            'month' => $this->month->format('Y-m'),
            'facturas' => $facturas,
            'boletas' => $boletas,
            'credit_notes' => $notas,
            'net' => [
                'subtotal' => round($facturas['subtotal'] + $boletas['subtotal'] - $notas['subtotal'], 2),
                'igv' => round($facturas['igv'] + $boletas['igv'] - $notas['igv'], 2),
                'total' => round($facturas['total'] + $boletas['total'] - $notas['total'], 2),
            ],
            'not_valid_count' => $invoices->count() - $valid->count(),
        ];
    }

    public function filename(): string
    {
        return "ventas-{$this->company->ruc}-{$this->month->format('Y-m')}.csv";
    }
}
