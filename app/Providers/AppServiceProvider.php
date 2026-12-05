<?php

namespace App\Providers;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\Services\HttpDocumentLookupAdapter;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Support\TenantContext;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            DocumentLookupInterface::class,
            HttpDocumentLookupAdapter::class
        );

        $this->app->bind(
            SunatGatewayInterface::class,
            GreenterSunatGateway::class
        );

        $this->app->scoped(TenantContext::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        $this->auditAuthentication();

        RateLimiter::for('api', function (Request $request) {
            $token = $request->attributes->get('api_token');

            return Limit::perMinute(120)->by($token ? 'token:'.$token->id : 'ip:'.$request->ip());
        });

        // Separate counters per route so asking for several links does not block the reset itself.
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(5)->by($request->route()?->getName().'|'.$request->ip()));

        RateLimiter::for('public-documents', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }

    /** Sign-ins, failed attempts and password resets go to the audit log of the user's company. */
    private function auditAuthentication(): void
    {
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                AuditLog::record('auth.login', 'Inició sesión', $event->user, [], $event->user->company_id, $event->user);
            }
        });

        Event::listen(Failed::class, function (Failed $event) {
            if ($event->user instanceof User) {
                AuditLog::record('auth.failed', 'Intento de inicio de sesión con contraseña incorrecta', $event->user, ['email' => $event->user->email], $event->user->company_id, $event->user);
            }
        });

        Event::listen(PasswordReset::class, function (PasswordReset $event) {
            if ($event->user instanceof User) {
                AuditLog::record('auth.password_reset', 'Definió una nueva contraseña', $event->user, [], $event->user->company_id, $event->user);
            }
        });
    }
}
