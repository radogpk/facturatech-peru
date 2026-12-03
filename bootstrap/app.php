<?php

use App\Http\Middleware\EnsureCompanyConfigured;
use App\Http\Middleware\EnsureUserHasCompany;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

// Prevent foreign OS-level JDBC variables (e.g. DB_URL=jdbc:postgresql://...) from overriding local .env settings.
if (is_file(dirname(__DIR__).'/.env')) {
    $osDbUrl = $_ENV['DB_URL'] ?? $_SERVER['DB_URL'] ?? getenv('DB_URL') ?: '';
    if (is_string($osDbUrl) && str_starts_with($osDbUrl, 'jdbc:')) {
        foreach (['DB_URL', 'DB_PASSWORD'] as $foreignKey) {
            unset($_ENV[$foreignKey], $_SERVER[$foreignKey]);
            putenv($foreignKey);
        }
    }
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');

        $middleware->alias([
            'company.assigned' => EnsureUserHasCompany::class,
            'company.configured' => EnsureCompanyConfigured::class,
        ]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
