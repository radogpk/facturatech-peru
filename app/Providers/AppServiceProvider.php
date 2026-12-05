<?php

namespace App\Providers;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\Services\HttpDocumentLookupAdapter;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Support\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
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

        RateLimiter::for('api', function (Request $request) {
            $token = $request->attributes->get('api_token');

            return Limit::perMinute(120)->by($token ? 'token:'.$token->id : 'ip:'.$request->ip());
        });
    }
}
