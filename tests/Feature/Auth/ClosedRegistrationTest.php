<?php

use App\Models\Company;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('registration routes return 404 and links are hidden when registration is closed', function () {
    $this->withoutVite();
    config(['auth.registration_enabled' => false]);

    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'name' => 'Intruso',
        'email' => 'intruso@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    expect(User::where('email', 'intruso@example.com')->exists())->toBeFalse();

    $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('canRegister', false));
});

test('users:create onboards a new owner and prints a password setup link', function () {
    $this->artisan('users:create', ['email' => 'Duenio@Polleria.pe', '--name' => 'Dueño'])
        ->expectsOutputToContain('Usuario creado: duenio@polleria.pe')
        ->expectsOutputToContain('/reset-password/')
        ->assertSuccessful();

    $user = User::where('email', 'duenio@polleria.pe')->sole();
    expect($user->company_id)->toBeNull()
        ->and($user->role)->toBe('admin')
        ->and($user->email_verified_at)->not->toBeNull();
});

test('users:create can attach a cashier to an existing company and rejects bad input', function () {
    $company = Company::factory()->create(['ruc' => '20600123456']);

    $this->artisan('users:create', ['email' => 'caja@polleria.pe', '--ruc' => '20600123456', '--role' => 'cashier'])
        ->assertSuccessful();
    expect(User::where('email', 'caja@polleria.pe')->value('company_id'))->toBe($company->id);

    $this->artisan('users:create', ['email' => 'caja@polleria.pe'])->assertFailed();
    $this->artisan('users:create', ['email' => 'otro@polleria.pe', '--ruc' => '20999999999'])->assertFailed();
    $this->artisan('users:create', ['email' => 'otro@polleria.pe', '--role' => 'superuser'])->assertFailed();
    $this->artisan('users:create', ['email' => 'no-es-correo'])->assertFailed();
});
