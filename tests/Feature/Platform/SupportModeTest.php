<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Support\SupportMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->operator = User::factory()->create(['company_id' => null, 'is_platform_admin' => true]);
    $this->company = Company::factory()->create(['razon_social' => 'IMPRESORAS INDUSTRIALES SAC']);
    $this->cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);
    $this->owner = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin', 'email' => 'dueno@impresoras.pe']);
    Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'CLIENTE DEL COMERCIO']);
    Customer::factory()->create(['company_id' => Company::factory()->create()->id, 'name' => 'CLIENTE DE OTRO']);
});

test('the platform admin sees the merchant account as its admin, and it is logged for the merchant', function () {
    $this->actingAs($this->operator)->post("/platform/companies/{$this->company->id}/support")->assertRedirect('/dashboard');

    $this->get('/customers')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 1)
        ->where('customers.data.0.name', 'CLIENTE DEL COMERCIO')
        ->where('auth.user.email', 'dueno@impresoras.pe')
        ->where('support.company', 'IMPRESORAS INDUSTRIALES SAC')
        ->where('support.as', 'dueno@impresoras.pe'));

    $log = AuditLog::where('action', 'support.started')->first();
    expect($log->company_id)->toBe($this->company->id)
        ->and($log->actor)->toBe($this->operator->email);
});

test('support mode is read only', function () {
    $this->actingAs($this->operator)->post("/platform/companies/{$this->company->id}/support");

    $this->from('/customers')->post('/customers', ['doc_type' => '1', 'doc_number' => '12345678', 'name' => 'NUEVO'])
        ->assertStatus(303)
        ->assertSessionHas('error');
    $this->from('/settings/security')->put('/settings/password', ['current_password' => 'x', 'password' => 'y', 'password_confirmation' => 'y'])
        ->assertStatus(303);

    expect(Customer::withoutGlobalScopes()->where('doc_number', '12345678')->exists())->toBeFalse();
});

test('leaving support mode returns to the platform as the admin, and the merchant is told', function () {
    $this->actingAs($this->operator)->post("/platform/companies/{$this->company->id}/support");
    $this->post('/support/stop')->assertRedirect('/platform');

    $this->get('/platform')->assertOk()->assertInertia(fn (Assert $page) => $page->where('support', null)->where('auth.user.id', $this->operator->id));
    expect(AuditLog::where('action', 'support.stopped')->where('company_id', $this->company->id)->exists())->toBeTrue();
});

test('support mode ends by itself after an hour', function () {
    $this->actingAs($this->operator)->post("/platform/companies/{$this->company->id}/support");
    $this->travel(SupportMode::MINUTES + 1)->minutes();

    $this->get('/platform')->assertOk()->assertInertia(fn (Assert $page) => $page->where('support', null));
});

test('only the platform admin can start it, and a session flag alone grants nothing', function () {
    $this->actingAs($this->owner)->post("/platform/companies/{$this->company->id}/support")->assertForbidden();

    $other = Company::factory()->create();
    $otherOwner = User::factory()->create(['company_id' => $other->id, 'role' => 'admin']);
    $this->actingAs($this->cashier)
        ->withSession([SupportMode::SESSION_KEY => ['company_id' => $other->id, 'user_id' => $otherOwner->id, 'expires_at' => now()->addHour()->getTimestamp()]])
        ->get('/customers')
        ->assertInertia(fn (Assert $page) => $page->where('auth.user.id', $this->cashier->id)->where('support', null));
});

test('a company without users cannot be viewed', function () {
    $empty = Company::factory()->create();
    $this->actingAs($this->operator)->from('/platform')->post("/platform/companies/{$empty->id}/support")
        ->assertRedirect('/platform')
        ->assertSessionHas('error');
});
