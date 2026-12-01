<?php

namespace App\Modules\ServiceDesk\Services;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

class SequentialCodeGenerator
{
    /**
     * Generate the next tenant-scoped sequential code inside an active transaction.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function next(int $companyId, string $modelClass, string $prefix): string
    {
        Company::whereKey($companyId)->lockForUpdate()->first();

        $pattern = '/^' . preg_quote($prefix, '/') . '-(\d+)$/';
        $maxSuffix = $modelClass::query()
            ->where('company_id', $companyId)
            ->where('code', 'like', $prefix . '-%')
            ->pluck('code')
            ->map(fn (string $code): int => preg_match($pattern, $code, $matches) ? (int) $matches[1] : 0)
            ->max() ?? 0;

        return sprintf('%s-%04d', $prefix, $maxSuffix + 1);
    }
}
