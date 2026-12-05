<?php

namespace App\Models;

use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Who did what, from where. Written only through record(); the table is append-only (database trigger).
 * Deliberately not tenant-scoped: queries filter by company_id explicitly.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata  never secrets: no passwords, tokens or certificate contents
     */
    public static function record(string $action, string $description, ?Model $subject = null, array $metadata = [], ?int $companyId = null, ?User $actor = null): self
    {
        $user = $actor ?? Auth::user();
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $apiToken = $request?->attributes->get('api_token');

        return self::create([
            'company_id' => $companyId ?? $subject?->getAttribute('company_id') ?? TenantContext::companyId() ?? $user?->company_id,
            'user_id' => $user?->id,
            'api_token_id' => $apiToken?->id,
            'actor' => $user?->email ?? ($apiToken ? "API: {$apiToken->name}" : 'Sistema'),
            'action' => $action,
            'description' => mb_substr($description, 0, 255),
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'metadata' => $metadata === [] ? null : $metadata,
            'ip' => $request?->ip(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function apiToken(): BelongsTo
    {
        return $this->belongsTo(ApiToken::class);
    }
}
