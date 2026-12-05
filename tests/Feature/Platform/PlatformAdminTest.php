<?php

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Series;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

function platformInvoice(Company $company, array $attributes = []): Invoice
{
    static $number = 0;
    $number++;
    $customer = Customer::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000'],
        ['name' => 'CLIENTES VARIOS'],
    );

    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'sunat_env' => $company->sunat_env, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => $number,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'accepted', 'public_token' => 'tok'.$number.uniqid(),
    ], $attributes));
}

test('only platform admins can open the platform panel', function () {
    $company = Company::factory()->create();
    $tenantAdmin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    $this->get('/platform')->assertRedirect('/login');
    $this->actingAs($tenantAdmin)->get('/platform')->assertForbidden();
    $this->actingAs($tenantAdmin)->post("/platform/companies/{$company->id}/suspend", ['reason' => 'x'])->assertForbidden();
    expect($company->fresh()->is_active)->toBeTrue();
});

test('platform panel lists every company with usage and documents needing attention, ignoring the admin own tenant scope', function () {
    $this->withoutVite();
    $ownCompany = Company::factory()->create(['razon_social' => 'MI EMPRESA SAC']);
    $operator = User::factory()->create(['company_id' => $ownCompany->id]);
    $operator->forceFill(['is_platform_admin' => true])->save();

    $tenant = Company::factory()->create(['razon_social' => 'POLLERIA EL SABOR SAC', 'cdt_pem_path' => 'tenants/x/cert.pem.enc', 'sunat_env' => 'prod']);
    User::factory()->count(2)->create(['company_id' => $tenant->id]);
    ApiToken::issue($tenant, 'App delivery');
    platformInvoice($tenant, ['total' => 50]);
    platformInvoice($tenant, ['total' => 70, 'sunat_status' => 'rejected', 'sunat_code' => '2017', 'sunat_message' => 'RUC no existe']);
    platformInvoice($tenant, ['total' => 20, 'sunat_status' => 'pending_send', 'sunat_deadline_at' => now()->addHours(5)]);
    platformInvoice($tenant, ['total' => 30, 'sunat_status' => 'pending_send', 'sunat_deadline_at' => now()->addDays(5)]);

    $this->actingAs($operator)->get('/platform')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Index')
            ->where('totals.companies', 2)
            ->where('totals.ready', 1)
            ->where('totals.month_count', 4)
            ->has('companies', 2)
            ->where('companies.1.razon_social', 'POLLERIA EL SABOR SAC')
            ->where('companies.1.users_count', 2)
            ->where('companies.1.active_tokens', 1)
            ->where('companies.1.month_count', 4)
            ->where('companies.1.month_total', 170)
            ->where('companies.1.pending_count', 2)
            ->where('companies.1.problem_count', 1)
            ->has('attention', 2)
            ->where('attention.0.sunat_status', 'pending_send')
            ->where('attention.1.sunat_code', '2017'));
});

test('suspending a company blocks new documents on web and api but keeps reads and SUNAT sending', function () {
    Queue::fake();
    $operator = User::factory()->create();
    $operator->forceFill(['is_platform_admin' => true])->save();
    $tenant = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc']);
    Series::create(['company_id' => $tenant->id, 'doc_type' => '03', 'prefix' => 'B001', 'current_number' => 0]);
    $cashier = User::factory()->create(['company_id' => $tenant->id, 'role' => 'cashier']);
    [, $plain] = ApiToken::issue($tenant, 'App delivery');
    $existing = platformInvoice($tenant, ['sunat_status' => 'pending_send']);

    $this->actingAs($operator)->post("/platform/companies/{$tenant->id}/suspend", [])->assertSessionHasErrors('reason');
    $this->actingAs($operator)->post("/platform/companies/{$tenant->id}/suspend", ['reason' => 'Pago pendiente'])->assertRedirect();

    expect($tenant->fresh())
        ->is_active->toBeFalse()
        ->suspended_reason->toBe('Pago pendiente')
        ->suspended_at->not->toBeNull();

    $this->actingAs($cashier)->from('/invoices/create')->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $existing->customer_id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Pollo', 'quantity' => 1, 'unit_price' => 20, 'igv_type' => '10']],
    ])->assertRedirect('/invoices/create')->assertSessionHas('error');

    $this->actingAs($cashier)->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('companySuspension.reason', 'Pago pendiente'));

    $this->actingAs($cashier)->post("/invoices/{$existing->id}/retry")->assertRedirect();
    Queue::assertPushed(SendInvoiceToSunatJob::class);

    auth()->logout();
    $this->withToken($plain)->getJson("/api/v1/invoices/{$existing->id}")->assertOk();
    $this->withToken($plain)->postJson('/api/v1/invoices', [
        'external_id' => 'PED-1', 'doc_type' => '03',
        'items' => [['description' => 'Pollo', 'quantity' => 1, 'unit_price' => 20]],
    ])->assertForbidden();

    expect(Invoice::withoutGlobalScopes()->count())->toBe(1);

    $this->actingAs($operator)->post("/platform/companies/{$tenant->id}/reactivate")->assertRedirect();
    expect($tenant->fresh())->is_active->toBeTrue()->suspended_reason->toBeNull();
});

test('users:platform-admin grants and revokes panel access', function () {
    $user = User::factory()->create(['email' => 'yo@miempresa.pe']);

    $this->artisan('users:platform-admin', ['email' => 'yo@miempresa.pe'])->assertSuccessful();
    expect($user->fresh()->is_platform_admin)->toBeTrue();

    $this->artisan('users:platform-admin', ['email' => 'yo@miempresa.pe', '--revoke' => true])->assertSuccessful();
    expect($user->fresh()->is_platform_admin)->toBeFalse();

    $this->artisan('users:platform-admin', ['email' => 'nadie@miempresa.pe'])->assertFailed();
});

test('is_platform_admin cannot be set through profile update', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patch('/settings/profile', [
        'name' => 'Nuevo nombre',
        'email' => $user->email,
        'is_platform_admin' => true,
    ]);

    expect($user->fresh()->is_platform_admin)->toBeFalse();
});
