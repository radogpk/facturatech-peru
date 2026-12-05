<?php

namespace App\Modules\BillingCore\Services;

use App\Models\Company;
use App\Models\Invoice;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monthly sales listing for the company's accountant (similar to the Registro de Ventas columns).
 * Credit notes are reported with negative amounts so totals net out.
 *
 * Built to stay flat as a merchant grows: the summary is one aggregate query, and the export streams the
 * month in chunks instead of loading every document and its lines at once.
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

    public const CHUNK = 500;

    /** The month's documents in this company's current environment, served by (company_id, sunat_env, issue_date). */
    private function query(): Builder
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $this->company->id)
            ->where('sunat_env', $this->company->sunat_env)
            ->whereBetween('issue_date', [$this->month->toDateString(), $this->month->endOfMonth()->toDateString()]);
    }

    /** @return Builder<Invoice> */
    private function listing(): Builder
    {
        return $this->query()
            ->with([
                'customer' => fn ($q) => $q->withoutGlobalScopes(),
                'relatedInvoice' => fn ($q) => $q->withoutGlobalScopes(),
                'items',
            ])
            ->orderBy('issue_date')
            ->orderBy('series')
            ->orderBy('number')
            ->orderBy('id');
    }

    /** @return Collection<int, Invoice> */
    public function invoices(): Collection
    {
        return $this->listing()->get();
    }

    /**
     * One CSV row per document, read CHUNK documents (with their lines) at a time.
     *
     * @return Generator<int, array<int, string|float|int|null>>
     */
    public function rows(): Generator
    {
        foreach ($this->listing()->lazy(self::CHUNK) as $invoice) {
            yield $this->row($invoice);
        }
    }

    /** @return array<int, string|float|int|null> */
    private function row(Invoice $invoice): array
    {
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
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        // Totals are in soles: documents in dollars count at their own exchange rate, rounded per document
        // exactly like Invoice::inSoles so the screen and the CSV agree to the cent.
        $soles = fn (string $column) => "SUM(ROUND({$column} * CASE WHEN currency = 'PEN' THEN 1 ELSE COALESCE(exchange_rate, 1) END, 2))";

        $byType = $this->query()
            ->whereIn('sunat_status', self::VALID_STATUSES)
            ->groupBy('doc_type')
            ->select('doc_type', DB::raw('COUNT(*) AS count'))
            ->addSelect(DB::raw($soles('subtotal').' AS subtotal'), DB::raw($soles('igv').' AS igv'), DB::raw($soles('total').' AS total'))
            ->toBase()
            ->get()
            ->keyBy('doc_type');

        $totals = fn (string $docType) => [
            'count' => (int) ($byType[$docType]->count ?? 0),
            'subtotal' => round((float) ($byType[$docType]->subtotal ?? 0), 2),
            'igv' => round((float) ($byType[$docType]->igv ?? 0), 2),
            'total' => round((float) ($byType[$docType]->total ?? 0), 2),
        ];

        $facturas = $totals('01');
        $boletas = $totals('03');
        $notas = $totals('07');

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
            'not_valid_count' => $this->query()->whereNotIn('sunat_status', self::VALID_STATUSES)->count(),
        ];
    }

    public function filename(): string
    {
        return "ventas-{$this->company->ruc}-{$this->month->format('Y-m')}.csv";
    }
}
