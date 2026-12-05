<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Integration token that lets an external system (e.g. the delivery app) issue CPE for one company.
 * Only the SHA-256 hash is stored; the plain token is shown once at creation.
 */
class ApiToken extends Model
{
    public const PREFIX = 'ft_';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return array{0: ApiToken, 1: string} the stored token and its plain-text value */
    public static function issue(Company $company, string $name, ?User $createdBy = null): array
    {
        $plain = self::PREFIX.Str::random(40);

        $token = self::create([
            'company_id' => $company->id,
            'created_by' => $createdBy?->id,
            'name' => $name,
            'token_hash' => self::hash($plain),
            'token_prefix' => substr($plain, 0, 10),
        ]);

        return [$token, $plain];
    }

    public static function findActive(string $plain): ?self
    {
        if (! str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        return self::where('token_hash', self::hash($plain))->whereNull('revoked_at')->first();
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
