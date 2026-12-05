<?php

use App\Http\Middleware\ApplySupportMode;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureCompanyConfigured;
use App\Http\Middleware\EnsureCompanyIsActive;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureRegistrationIsOpen;
use App\Http\Middleware\EnsureUserHasCompany;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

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
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: '*');
        $middleware->append(SecurityHeaders::class);

        $middleware->alias([
            'company.assigned' => EnsureUserHasCompany::class,
            'company.configured' => EnsureCompanyConfigured::class,
            'registration.open' => EnsureRegistrationIsOpen::class,
            'api.token' => AuthenticateApiToken::class,
            'company.active' => EnsureCompanyIsActive::class,
            'platform.admin' => EnsurePlatformAdmin::class,
        ]);

        $middleware->web(append: [
            ApplySupportMode::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
