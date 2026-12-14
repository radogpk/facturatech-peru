<?php

namespace App\Models;

use App\Modules\Tenancy\Services\UbigeoCatalog;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = [
        'sunat_sol_pass_enc',
        'cdt_pem_path',
        'webhook_secret_enc',
    ];

    protected function casts(): array
    {
        return [
            'sunat_sol_pass_enc' => 'encrypted',
            'webhook_secret_enc' => 'encrypted',
            'cdt_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'suspended_at' => 'datetime',
            'monthly_quota' => 'integer',
            'paid_until' => 'date',
            'plan_price' => 'decimal:2',
            'billing_months' => 'integer',
        ];
    }

    /** Certificate and SOL credentials are in place, so CPE can be signed and sent. */
    public function isReadyToIssue(): bool
    {
        return ! empty($this->cdt_pem_path) && ! empty($this->sunat_sol_user);
    }

    /** Resolved geographical location (distrito - provincia - departamento) from columns or INEI catalog. */
    public function locationLabel(): ?string
    {
        $dep = $this->departamento;
        $prov = $this->provincia;
        $dist = $this->distrito;

        if ((! $dep || ! $prov || ! $dist) && $this->ubigeo) {
            $resolved = UbigeoCatalog::find($this->ubigeo);
            if ($resolved !== null) {
                $dep = $dep ?: $resolved['departamento'];
                $prov = $prov ?: $resolved['provincia'];
                $dist = $dist ?: $resolved['distrito'];
            }
        }

        $parts = array_values(array_filter([$dist, $prov, $dep]));

        return $parts !== [] ? implode(' - ', $parts) : null;
    }

    /** Facturas and boletas issued this calendar month (credit notes never count against the plan). */
    public function monthlyUsage(): int
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('sunat_env', 'prod') // beta tests do not use up the plan
            ->whereIn('doc_type', ['01', '03'])
            ->where('issued_at', '>=', now()->startOfMonth())
            ->count();
    }

    public function quotaReached(): bool
    {
        return $this->monthly_quota !== null && $this->monthlyUsage() >= $this->monthly_quota;
    }

    public function subscriptionPayments(): HasMany
    {
        return $this->hasMany(SubscriptionPayment::class);
    }

    /** Company admins who receive operational alerts by email. */
    public function admins(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'admin');
    }

    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    public function series(): HasMany
    {
        return $this->hasMany(Series::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
