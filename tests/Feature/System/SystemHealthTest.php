<?php

use App\Models\User;
use App\Support\DatabaseBackup;
use App\Support\SystemHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function healthStatus(string $key): array
{
    return collect(SystemHealth::checks())->firstWhere('key', $key);
}

beforeEach(function () {
    Storage::fake('local');
    config(['queue.default' => 'database']);
});

test('a stopped scheduler is reported as a failure, a recent heartbeat as healthy', function () {
    expect(healthStatus('scheduler')['status'])->toBe('fail');

    SystemHealth::heartbeat();
    expect(healthStatus('scheduler')['status'])->toBe('ok');

    $this->travel(20)->minutes();
    expect(healthStatus('scheduler'))->status->toBe('fail')->detail->toContain('20 min');
});

test('jobs waiting too long mean the queue worker is down', function () {
    expect(healthStatus('queue')['status'])->toBe('ok');

    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(30)->timestamp, 'created_at' => now()->subMinutes(30)->timestamp]);

    expect(healthStatus('queue'))->status->toBe('fail')->detail->toContain('30 min');
});

test('backups are healthy within a day and fail when they stop', function () {
    expect(healthStatus('backup')['status'])->toBe('warn');

    Cache::forever(DatabaseBackup::LAST_BACKUP_CACHE_KEY, ['path' => 'backups/x', 'bytes' => 2048, 'rows' => 10, 'at' => now()->toIso8601String()]);
    expect(healthStatus('backup')['status'])->toBe('ok');

    $this->travel(3)->days();
    expect(healthStatus('backup')['status'])->toBe('fail');
});

test('mail without SMTP and unsafe production settings are flagged', function () {
    config(['mail.default' => 'log']);
    expect(healthStatus('mail')['status'])->toBe('warn');

    app()->detectEnvironment(fn () => 'production');
    config(['app.debug' => true, 'app.url' => 'http://facturas.example.com', 'session.secure' => false, 'auth.registration_enabled' => false]);

    expect(healthStatus('config'))->status->toBe('fail')->detail->toContain('APP_DEBUG')->detail->toContain('https');
});

test('storage is probed by writing, reading and deleting a file', function () {
    expect(healthStatus('storage')['status'])->toBe('ok')
        ->and(Storage::disk('local')->allFiles('health'))->toBe([]);
});

test('system:check fails when something is broken, and the platform panel shows the status', function () {
    $this->artisan('system:check')->assertFailed();

    SystemHealth::heartbeat();
    $this->withoutVite();
    $operator = User::factory()->create(['company_id' => null]);
    $operator->forceFill(['is_platform_admin' => true])->save();

    $this->actingAs($operator)->get('/platform')->assertInertia(fn (Assert $page) => $page
        ->has('health', 7)
        ->where('health.2.key', 'scheduler')
        ->where('health.2.status', 'ok'));
});
