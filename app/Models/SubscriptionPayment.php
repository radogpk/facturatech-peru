<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A payment of a merchant to the platform (the app's own subscription, not a SUNAT document). */
class SubscriptionPayment extends Model
{
    public const METHODS = ['yape' => 'Yape', 'plin' => 'Plin', 'transferencia' => 'Transferencia', 'efectivo' => 'Efectivo', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'date',
            'period_from' => 'date',
            'period_to' => 'date',
            'months' => 'integer',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
