<?php

namespace App\Models\Concerns;

use App\Models\Company;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $contextCompanyId = TenantContext::companyId();
            if ($contextCompanyId !== null) {
                $builder->where($builder->qualifyColumn('company_id'), $contextCompanyId);

                return;
            }

            $user = Auth::user();
            if ($user) {
                if ($user->company_id) {
                    $builder->where($builder->qualifyColumn('company_id'), $user->company_id);
                } else {
                    $builder->whereRaw('1 = 0');
                }
            }
        });

        static::creating(function (Model $model): void {
            $companyId = TenantContext::companyId() ?? Auth::user()?->company_id;
            if ($companyId) {
                $model->company_id = $companyId;
            }
        });

        static::updating(function (Model $model): void {
            $companyId = TenantContext::companyId() ?? Auth::user()?->company_id;
            if ($companyId && $model->isDirty('company_id')) {
                $model->company_id = $model->getOriginal('company_id') ?? $companyId;
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
