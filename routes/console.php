<?php

use App\Support\SystemHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invoices:rescue-pending')->everyTenMinutes();
Schedule::command('invoices:alert-deadlines')->hourly();
Schedule::command('backup:run')->dailyAt('03:15')->timezone('America/Lima')->onOneServer();

// Lets /platform and system:check tell whether the scheduler is really running (it stops when a free server sleeps).
Schedule::call(fn () => SystemHealth::heartbeat())->everyMinute()->name('system-heartbeat');
