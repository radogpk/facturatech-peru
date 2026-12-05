<?php

use App\Http\Controllers\Settings\PasswordController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('settings/password', [PasswordController::class, 'update'])->name('password.update');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('settings/security/two-factor', [SecurityController::class, 'enable'])->name('two-factor.enable');
        Route::post('settings/security/two-factor/confirm', [SecurityController::class, 'confirm'])->name('two-factor.confirm');
        Route::post('settings/security/two-factor/recovery-codes', [SecurityController::class, 'regenerateRecoveryCodes'])->name('two-factor.recovery-codes');
        Route::delete('settings/security/two-factor', [SecurityController::class, 'disable'])->name('two-factor.disable');
        Route::delete('settings/security/sessions', [SecurityController::class, 'destroyOtherSessions'])->name('sessions.destroy-others');
    });

    Route::get('settings/appearance', function () {
        return Inertia::render('settings/appearance');
    })->name('appearance');
});
