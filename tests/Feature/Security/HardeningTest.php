<?php

use App\Models\Company;
use App\Models\User;
use App\Support\PublicUrlGuard;

test('every response carries baseline security headers', function () {
    $response = $this->get('/login');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()');

    $this->getJson('/api/v1/me')->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('HSTS is only sent over HTTPS', function () {
    expect($this->get('/login')->headers->has('Strict-Transport-Security'))->toBeFalse();
    expect($this->get('https://localhost/login')->headers->get('Strict-Transport-Security'))->toContain('max-age=31536000');
});

test('password reset requests are rate limited per client', function () {
    foreach (range(1, 5) as $_) {
        $this->post('/forgot-password', ['email' => 'nadie@correo.pe'])->assertStatus(302);
    }

    $this->post('/forgot-password', ['email' => 'nadie@correo.pe'])->assertStatus(429);
    $this->post('/reset-password', ['token' => 'x', 'email' => 'nadie@correo.pe', 'password' => 'x', 'password_confirmation' => 'x'])->assertStatus(302);
});

test('public document links are rate limited per IP', function () {
    foreach (range(1, 60) as $_) {
        $this->get('/p/no-existe')->assertNotFound();
    }

    $this->get('/p/no-existe')->assertStatus(429);
});

test('webhook settings reject domains that resolve to internal addresses', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    PublicUrlGuard::resolveUsing(fn (string $host) => $host === 'rebind.example.com' ? ['127.0.0.1'] : []);

    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://rebind.example.com/hook'])->assertSessionHasErrors('url');
    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://no-existe.example.com/hook'])->assertSessionHasErrors('url');
    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://printer.local/hook'])->assertSessionHasErrors('url');
    expect($company->fresh()->webhook_url)->toBeNull();
});

test('url guard pins delivery to the checked IP', function () {
    expect(PublicUrlGuard::pinOption('https://hooks.example.com/sunat', '203.0.113.10'))
        ->toBe([CURLOPT_RESOLVE => ['hooks.example.com:443:203.0.113.10']])
        ->and(PublicUrlGuard::pinOption('https://hooks.example.com:8443/x', '2001:db8::1'))
        ->toBe([CURLOPT_RESOLVE => ['hooks.example.com:8443:[2001:db8::1]']]);
});
