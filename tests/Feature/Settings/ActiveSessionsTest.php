<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Support\ActiveSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
const WINDOWS_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

beforeEach(function () {
    config(['session.driver' => 'database']);
    $this->user = User::factory()->create(['password' => Hash::make('secreta-123'), 'remember_token' => 'old-token']);
    $this->other = User::factory()->create();

    $row = fn (string $id, int $userId, string $agent, int $minutesAgo) => [
        'id' => $id, 'user_id' => $userId, 'ip_address' => '190.12.0.1', 'user_agent' => $agent, 'payload' => '',
        'last_activity' => now()->subMinutes($minutesAgo)->getTimestamp(),
    ];
    DB::table('sessions')->insert([
        $row('phone-session', $this->user->id, IPHONE, 5),
        $row('stale-session', $this->user->id, WINDOWS_CHROME, 60 * 24 * 3),
        $row('someone-else', $this->other->id, WINDOWS_CHROME, 1),
    ]);
});

test('my account lists the devices where I am signed in, without exposing session ids', function () {
    $this->actingAs($this->user)->get('/settings/security')->assertInertia(fn (Assert $page) => $page
        ->has('sessions', 1)
        ->where('sessions.0.device', 'Safari en iPhone')
        ->where('sessions.0.mobile', true)
        ->where('sessions.0.current', false)
        ->where('sessions.0.key', fn (string $key) => $key !== 'phone-session' && strlen($key) === 16));
});

test('closing the other sessions needs the password and leaves other users alone', function () {
    $this->actingAs($this->user)->delete('/settings/security/sessions', ['password' => 'incorrecta'])->assertSessionHasErrors('password');
    expect(DB::table('sessions')->where('id', 'phone-session')->exists())->toBeTrue();

    $this->actingAs($this->user)->delete('/settings/security/sessions', ['password' => 'secreta-123'])
        ->assertSessionHas('success'); // the phone, plus the session of the previous test request (tests send no cookies)

    expect(DB::table('sessions')->where('id', 'phone-session')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue()
        ->and($this->user->fresh()->remember_token)->not->toBe('old-token')
        ->and(AuditLog::where('action', 'auth.sessions_closed')->exists())->toBeTrue();
});

test('changing the password signs out the other devices', function () {
    $this->actingAs($this->user)->put('/settings/password', [
        'current_password' => 'secreta-123', 'password' => 'nueva-clave-456', 'password_confirmation' => 'nueva-clave-456',
    ])->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', 'phone-session')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'someone-else')->exists())->toBeTrue();
});

test('devices are described in plain words', function () {
    expect(ActiveSessions::describe(WINDOWS_CHROME))->toBe(['device' => 'Chrome en Windows', 'mobile' => false])
        ->and(ActiveSessions::describe('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'))->toBe(['device' => 'Chrome en Android', 'mobile' => true])
        ->and(ActiveSessions::describe('curl/8.0')['device'])->toBe('Navegador');
});
