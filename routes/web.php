<?php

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
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
