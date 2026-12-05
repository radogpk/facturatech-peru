<?php

namespace App\Support;

/**
 * Company resolved for the current request when there is no logged-in user (API token requests).
 * Bound as a scoped instance, so it is reset between requests and queued jobs.
 */
class TenantContext
{
    public ?int $companyId = null;

    public static function companyId(): ?int
    {
        return app(self::class)->companyId;
    }

    public static function set(int $companyId): void
    {
        app(self::class)->companyId = $companyId;
    }

    public static function clear(): void
    {
        app(self::class)->companyId = null;
    }
}
