<?php

namespace App\Modules\BillingCore\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Support\Collection;

/**
 * What has already been credited on a factura/boleta, so credit notes never return more than was sold.
 *
 * - "Full" reasons (anulación, error en RUC/descripción, devolución total) credit the whole document and
 *   are only allowed while nothing has been credited yet.
 * - "Devolución por ítem" (07) credits some quantities per line, up to what is still pending on each line.
 */
class CreditNoteBalance
{
    public const FULL_REASONS = ['01', '02', '03', '06'];

    public const PARTIAL_REASONS = ['07'];

    /** Credit notes in these statuses never became valid at SUNAT, so they do not count. */
    public const VOID_STATUSES = ['rejected', 'failed_permanent'];

    /**
     * @param  Collection<int, Invoice>  $notes  valid (non-void) credit notes on the original
     * @param  array<int, float>  $creditedByLine  original line id => quantity already credited
     */
    private function __construct(
        public readonly Invoice $original,
        public readonly Collection $notes,
        public readonly ?Invoice $fullNote,
        public readonly array $creditedByLine,
    ) {}

    public static function for(Invoice $original): self
    {
        $notes = Invoice::withoutGlobalScopes()
            ->where('company_id', $original->company_id)
            ->where('doc_type', '07')
            ->where('related_invoice_id', $original->id)
            ->whereNotIn('sunat_status', self::VOID_STATUSES)
            ->orderBy('id')
            ->get();

        $linked = InvoiceItem::query()
            ->whereIn('invoice_id', $notes->pluck('id'))
            ->whereNotNull('source_item_id')
            ->get(['invoice_id', 'source_item_id', 'quantity']);

        // Notes issued before per-line tracking existed always covered the whole document.
        $notesWithLines = $linked->pluck('invoice_id')->unique();
        $fullNote = $notes->first(fn (Invoice $note) => in_array($note->credit_note_reason_code, self::FULL_REASONS, true)
            || ! $notesWithLines->contains($note->id));

        $credited = [];
        foreach ($linked as $line) {
            $credited[$line->source_item_id] = round(($credited[$line->source_item_id] ?? 0) + (float) $line->quantity, 3);
        }

        return new self($original, $notes, $fullNote, $credited);
    }

    public function remainingFor(InvoiceItem $line): float
    {
        if ($this->fullNote !== null) {
            return 0.0;
        }

        return max(0.0, round((float) $line->quantity - ($this->creditedByLine[$line->id] ?? 0.0), 3));
    }

    public function canIssueFull(): bool
    {
        return $this->notes->isEmpty();
    }

    public function hasPendingQuantities(): bool
    {
        $this->original->loadMissing('items');

        return $this->original->items->contains(fn (InvoiceItem $line) => $this->remainingFor($line) > 0);
    }

    /** @return list<array{id: int, description: string, unit_code: string, quantity: float, remaining: float, unit_price: float}> */
    public function lines(): array
    {
        $this->original->loadMissing('items');

        return $this->original->items->map(fn (InvoiceItem $line) => [
            'id' => $line->id,
            'description' => $line->description,
            'unit_code' => $line->unit_code,
            'quantity' => (float) $line->quantity,
            'remaining' => $this->remainingFor($line),
            'unit_price' => (float) $line->unit_price,
        ])->values()->all();
    }
}
