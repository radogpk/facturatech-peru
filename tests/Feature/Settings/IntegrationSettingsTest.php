<?php

use App\Models\ApiToken;
use App\Models\Company;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('admin creates a token that is shown once, works on the api, and can be revoked', function () {
    $this->withoutVite();
    $company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc']);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    $this->actingAs($admin)->post('/settings/integrations/tokens', ['name' => 'App delivery'])
        ->assertRedirect('/settings/integrations')
        ->assertSessionHas('newToken');

    $plain = session('newToken');
    $token = ApiToken::where('company_id', $company->id)->sole();
    expect($plain)->toStartWith('ft_')
        ->and($token->token_hash)->toBe(hash('sha256', $plain))
        ->and($token->token_hash)->not->toContain($plain);

    $this->actingAs($admin)->get('/settings/integrations')
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Integrations')
            ->has('tokens', 1)
            ->missing('tokens.0.token_hash')
            ->where('tokens.0.name', 'App delivery'));

    auth()->logout();
    $this->withToken($plain)->getJson('/api/v1/me')->assertOk();

    $this->actingAs($admin)->delete("/settings/integrations/tokens/{$token->id}")->assertRedirect();
    auth()->logout();
    $this->withToken($plain)->getJson('/api/v1/me')->assertStatus(401);
});

test('cashiers and other tenants cannot manage integrations', function () {
    $company = Company::factory()->create();
    $other = Company::factory()->create();
    $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
    $otherAdmin = User::factory()->create(['company_id' => $other->id, 'role' => 'admin']);
    [$token] = ApiToken::issue($company, 'App delivery');

    $this->actingAs($cashier)->get('/settings/integrations')->assertForbidden();
    $this->actingAs($cashier)->post('/settings/integrations/tokens', ['name' => 'x'])->assertForbidden();

    $this->actingAs($otherAdmin)->delete("/settings/integrations/tokens/{$token->id}")->assertRedirect();
    expect($token->fresh()->revoked_at)->toBeNull();
});

test('webhook requires a public https url and generates a secret once', function () {
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'http://hooks.example.com/x'])
        ->assertSessionHasErrors('url');
    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://127.0.0.1/x'])
        ->assertSessionHasErrors('url');
    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://localhost/x'])
        ->assertSessionHasErrors('url');

    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://hooks.example.com/x'])
        ->assertSessionHas('newWebhookSecret');
    $secret = session('newWebhookSecret');
    expect($company->fresh()->webhook_secret_enc)->toBe($secret)
        ->and($company->fresh()->getRawOriginal('webhook_secret_enc'))->not->toBe($secret);

    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => 'https://hooks.example.com/y'])
        ->assertSessionMissing('newWebhookSecret');
    expect($company->fresh()->webhook_secret_enc)->toBe($secret);

    $this->actingAs($admin)->post('/settings/integrations/webhook', ['url' => null]);
    expect($company->fresh()->webhook_url)->toBeNull()
        ->and($company->fresh()->webhook_secret_enc)->toBeNull();
});
