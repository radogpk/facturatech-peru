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
        'detraction_amount', 'detraction_account', 'public_token', 'external_id',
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
            'retry_count' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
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
