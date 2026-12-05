<?php

use App\Http\Controllers\Api\V1\InvoiceApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['api.token', 'throttle:api'])->group(function () {
    Route::get('/me', [InvoiceApiController::class, 'me'])->name('api.v1.me');

    Route::get('/invoices', [InvoiceApiController::class, 'index'])->name('api.v1.invoices.index');
    Route::post('/invoices', [InvoiceApiController::class, 'store'])->name('api.v1.invoices.store');
    Route::get('/invoices/{id}', [InvoiceApiController::class, 'show'])->whereNumber('id')->name('api.v1.invoices.show');
    Route::post('/invoices/{id}/credit-notes', [InvoiceApiController::class, 'storeCreditNote'])->whereNumber('id')->name('api.v1.invoices.credit-notes.store');
});
