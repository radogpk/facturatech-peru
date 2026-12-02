<?php

namespace App\Models\Concerns;

use App\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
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
            $user = Auth::user();
            if ($user && $user->company_id) {
                $model->company_id = $user->company_id;
            }
        });

        static::updating(function (Model $model): void {
            $user = Auth::user();
            if ($user && $user->company_id && $model->isDirty('company_id')) {
                $model->company_id = $model->getOriginal('company_id') ?? $user->company_id;
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
