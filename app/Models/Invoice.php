<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Invoice extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

    /**
     * Fiscal data frozen once signed (also enforced by a database trigger). Corrections are made with a
     * credit note; only SUNAT tracking columns change after issue.
     */
    public const FROZEN_AFTER_ISSUE = [
        'company_id', 'customer_id', 'doc_type', 'series', 'number', 'issue_date', 'currency', 'operation_type',
        'subtotal', 'igv', 'total', 'hash_cpe', 'qr_payload', 'xml_path', 'related_invoice_id',
        'credit_note_reason_code', 'credit_note_reason_desc', 'detraction_code', 'detraction_percent',
        'detraction_amount', 'detraction_account', 'public_token', 'external_id', 'sunat_env',
        'payment_method', 'installments', 'exchange_rate',
    ];

    public const CURRENCY_SYMBOLS = ['PEN' => 'S/', 'USD' => 'US$'];

    /** SUNAT statuses grouped the way the document list filters them. */
    public const STATUS_GROUPS = [
        'accepted' => ['accepted', 'accepted_with_obs'],
        'queued' => ['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'],
        'attention' => ['rejected', 'failed_permanent', 'manual_review_needed', 'cdr_recovery_failed'],
    ];

    protected static function booted(): void
    {
        static::updating(function (Invoice $invoice) {
            if ($invoice->getOriginal('hash_cpe') !== null && $invoice->isDirty(self::FROZEN_AFTER_ISSUE)) {
                throw new LogicException("El comprobante {$invoice->series}-{$invoice->number} ya fue emitido: sus datos fiscales no se pueden modificar.");
            }
        });

        static::deleting(function (Invoice $invoice) {
            if ($invoice->getOriginal('hash_cpe') !== null) {
                throw new LogicException("El comprobante {$invoice->series}-{$invoice->number} ya fue emitido: no se puede eliminar, emite una nota de crédito.");
            }
        });
    }

    protected function casts(): array
    {
        return [
            'issue_date' => 'date:Y-m-d',
            'issued_at' => 'datetime',
            'sunat_deadline_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'subtotal' => 'float',
            'igv' => 'float',
            'total' => 'float',
            'detraction_percent' => 'float',
            'detraction_amount' => 'float',
            'exchange_rate' => 'float',
            'installments' => 'array',
            'settled_at' => 'datetime',
            'retry_count' => 'integer',
        ];
    }

    /** "S/ 1,234.50" or "US$ 1,234.50", in the document's currency. */
    public function money(float|int|string|null $amount): string
    {
        return (self::CURRENCY_SYMBOLS[$this->currency] ?? $this->currency).' '.number_format((float) $amount, 2);
    }

    /** The amount in soles: documents in dollars are converted with their own exchange rate. */
    public function inSoles(float|int|string|null $amount): float
    {
        return round((float) $amount * ($this->currency === 'PEN' ? 1 : (float) $this->exchange_rate), 2);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Credit notes issued against this document (any status: callers filter out the void ones). */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(Invoice::class, 'related_invoice_id')->withoutGlobalScopes()->where('doc_type', '07');
    }

    /** Collections received for a credit sale. */
    public function receivablePayments(): HasMany
    {
        return $this->hasMany(ReceivablePayment::class)->withoutGlobalScopes();
    }

    public function relatedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'related_invoice_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
