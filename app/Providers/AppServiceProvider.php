<?php

namespace App\Providers;

use App\Modules\Contacts\Contracts\DocumentLookupInterface;
use App\Modules\Contacts\Services\HttpDocumentLookupAdapter;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
