<?php

use App\Http\Controllers\Catalog\CustomerController;
use App\Http\Controllers\Catalog\ItemController;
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
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
