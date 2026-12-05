<?php

use App\Support\SystemHealth;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// onOneServer + withoutOverlapping (locks in the shared cache): safe even if two schedulers run during a
// deploy, and a slow run never starts a second copy that would send or alert twice.
Schedule::command('invoices:rescue-pending')->everyTenMinutes()->withoutOverlapping(15)->onOneServer();
Schedule::command('invoices:alert-deadlines')->hourly()->withoutOverlapping(60)->onOneServer();
Schedule::command('subscriptions:remind')->dailyAt('09:00')->timezone('America/Lima')->withoutOverlapping(30)->onOneServer();
Schedule::command('backup:run')->dailyAt('03:15')->timezone('America/Lima')->withoutOverlapping(120)->onOneServer();

// Lets /platform and system:check tell whether the scheduler is really running (it stops when a free server sleeps).
Schedule::call(fn () => SystemHealth::heartbeat())->everyMinute()->name('system-heartbeat');
