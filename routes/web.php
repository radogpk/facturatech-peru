<?php

use App\Http\Controllers\Catalog\CustomerController;
use App\Http\Controllers\Catalog\ItemController;
use App\Http\Controllers\ServiceDesk\QuotationController;
use App\Http\Controllers\ServiceDesk\ServiceOrderController;
use App\Http\Controllers\Tenancy\CompanySettingsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('welcome');
})->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', function () {
        return Inertia::render('dashboard');
    })->name('dashboard');

    Route::get('/settings/company', [CompanySettingsController::class, 'edit'])->name('settings.company.edit');
    Route::post('/settings/company', [CompanySettingsController::class, 'update'])->name('settings.company.update');

    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::get('/customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');

    Route::get('/items', [ItemController::class, 'index'])->name('items.index');
    Route::post('/items', [ItemController::class, 'store'])->name('items.store');

    Route::get('/service-orders', [ServiceOrderController::class, 'index'])->name('service-orders.index');
    Route::post('/service-orders', [ServiceOrderController::class, 'store'])->name('service-orders.store');
    Route::patch('/service-orders/{order}/status', [ServiceOrderController::class, 'updateStatus'])->name('service-orders.status');

    Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
    Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
    Route::get('/quotations/{quotation}/convert', [QuotationController::class, 'convert'])->name('quotations.convert');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
