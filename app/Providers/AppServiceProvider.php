<?php

namespace App\Providers;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\Services\HttpDocumentLookupAdapter;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
