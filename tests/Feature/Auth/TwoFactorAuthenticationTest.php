<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\User;
use App\Support\Totp;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/** A user with two-step verification already confirmed; returns its recovery codes. */
function withTwoFactor(User $user): array
{
    TwoFactor::begin($user);
    $codes = TwoFactor::confirm($user, Totp::codeAt($user->two_factor_secret, Totp::currentStep()));
    Cache::flush(); // the confirming code is spent; let the test sign in within the same 30 seconds

    return $codes;
}

function currentCode(User $user): string
{
    return Totp::codeAt($user->fresh()->two_factor_secret, Totp::currentStep());
}

test('TOTP matches the RFC 6238 reference values', function () {
    $secret = Totp::base32Encode('12345678901234567890');

    expect($secret)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ')
        ->and(Totp::base32Decode($secret))->toBe('12345678901234567890')
        ->and(Totp::codeAt($secret, Totp::currentStep(59), 8))->toBe('94287082')
        ->and(Totp::codeAt($secret, Totp::currentStep(1111111109), 8))->toBe('07081804')
        ->and(Totp::codeAt($secret, Totp::currentStep(2000000000), 8))->toBe('69279037')
        // One step of tolerance each way, nothing beyond.
        ->and(Totp::verify($secret, Totp::codeAt($secret, 100), 100 * 30 + 29))->toBe(100)
        ->and(Totp::verify($secret, Totp::codeAt($secret, 99), 100 * 30))->toBe(99)
        ->and(Totp::verify($secret, Totp::codeAt($secret, 98), 100 * 30))->toBeNull()
        ->and(Totp::verify($secret, 'abc123'))->toBeNull();
});

test('a user activates two-step verification by scanning the QR and confirming a code', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post('/settings/security/two-factor', ['password' => 'wrong'])->assertSessionHasErrors('password');
    $this->actingAs($user)->post('/settings/security/two-factor', ['password' => 'password'])->assertSessionHasNoErrors();

    $this->actingAs($user)->get('/settings/security')->assertInertia(fn (Assert $page) => $page
        ->component('settings/Security')
        ->where('twoFactor.pending', true)
        ->where('twoFactor.enabled', false)
        ->where('twoFactor.qr', fn (string $qr) => str_starts_with($qr, 'data:image/svg+xml;base64,')));

    // Pending is not active: signing in still needs only the password.
    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $this->actingAs($user)->post('/settings/security/two-factor/confirm', ['code' => '000000'])->assertSessionHasErrors('code');
    $this->actingAs($user)->post('/settings/security/two-factor/confirm', ['code' => currentCode($user)])
        ->assertRedirect('/settings/security')
        ->assertSessionHas('recoveryCodes', fn (array $codes) => count($codes) === TwoFactor::RECOVERY_CODES);

    $fresh = $user->fresh();
    expect($fresh->hasTwoFactorEnabled())->toBeTrue()
        ->and($fresh->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and(AuditLog::where('action', 'auth.two_factor_enabled')->where('user_id', $user->id)->exists())->toBeTrue();
});

test('signing in asks for the code after the password and a code works only once', function () {
    $user = User::factory()->create();
    withTwoFactor($user);

    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    $this->assertGuest();
    $this->get('/two-factor-challenge')->assertOk()->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge'));

    $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
    $this->assertGuest();

    $code = currentCode($user);
    $this->post('/two-factor-challenge', ['code' => $code])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);

    // The same code seen over someone's shoulder cannot be used again.
    $this->post('/logout');
    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/two-factor-challenge', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('a wrong password never reaches the code step', function () {
    $user = User::factory()->create();
    withTwoFactor($user);

    $this->post('/login', ['email' => $user->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
    $this->get('/two-factor-challenge')->assertRedirect('/login');
    expect(AuditLog::where('action', 'auth.failed')->where('user_id', $user->id)->exists())->toBeTrue();
});

test('a recovery code signs in once and is then spent', function () {
    $user = User::factory()->create();
    $codes = withTwoFactor($user);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/two-factor-challenge', ['recovery_code' => strtolower($codes[0])])->assertRedirect('/settings/security');
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->two_factor_recovery_codes)->toHaveCount(TwoFactor::RECOVERY_CODES - 1);

    $this->post('/logout');
    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    $this->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
    $this->assertGuest();
});

test('the code step expires and locks after repeated wrong codes', function () {
    $user = User::factory()->create();
    withTwoFactor($user);

    $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    foreach (range(1, 5) as $attempt) {
        $this->post('/two-factor-challenge', ['code' => '000000'])->assertSessionHasErrors('code');
    }
    $this->post('/two-factor-challenge', ['code' => currentCode($user)])->assertSessionHasErrors(['code' => 'Demasiados intentos. Espera 10 min e inténtalo de nuevo.']);
    $this->assertGuest();

    $this->travel(11)->minutes();
    $this->get('/two-factor-challenge')->assertRedirect('/login');
});

test('the platform panel requires two-step verification from its admins', function () {
    config(['auth.platform_requires_two_factor' => true]);
    $admin = User::factory()->create(['company_id' => null, 'is_platform_admin' => true]);

    $this->actingAs($admin)->get('/platform')->assertRedirect('/settings/security');
    $this->actingAs($admin)->get('/settings/security')->assertInertia(fn (Assert $page) => $page->where('required', true));

    withTwoFactor($admin);
    $this->actingAs($admin->fresh())->get('/platform')->assertOk();
});

test('turning it off needs the password, and the server command resets a lost phone', function () {
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    withTwoFactor($user);

    $this->actingAs($user)->delete('/settings/security/two-factor', ['password' => 'wrong'])->assertSessionHasErrors('password');
    expect($user->fresh()->hasTwoFactorEnabled())->toBeTrue();

    $this->artisan('users:reset-2fa', ['email' => $user->email])->assertSuccessful();
    expect($user->fresh()->hasTwoFactorEnabled())->toBeFalse()
        ->and(AuditLog::where('action', 'auth.two_factor_disabled')->where('company_id', $company->id)->exists())->toBeTrue();

    $this->post('/logout');
    $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/dashboard');
});
