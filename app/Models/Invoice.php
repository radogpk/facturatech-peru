<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends Model
{
    use BelongsToCompany;

    protected $guarded = ['id'];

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
