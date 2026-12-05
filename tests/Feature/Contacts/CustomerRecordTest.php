<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc', 'sunat_env' => 'prod']);
    $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);
    $this->customer = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '6', 'doc_number' => '20111111111', 'name' => 'GRÁFICA PÉREZ SAC']);
});

function issuedTo(Customer $customer, int $number, array $overrides = []): Invoice
{
    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $customer->company_id, 'customer_id' => $customer->id, 'doc_type' => '01', 'series' => 'F001', 'number' => $number,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => "x/{$customer->company_id}/{$number}.xml",
        'sunat_status' => 'accepted', 'sunat_env' => 'prod', 'public_token' => Str::random(48),
    ], $overrides));
}

test('the customer list is paginated and searched without accents', function () {
    Customer::factory()->count(35)->create(['company_id' => $this->company->id]);
    $other = Company::factory()->create();
    Customer::factory()->create(['company_id' => $other->id, 'name' => 'GRAFICA PEREZ DE OTRA EMPRESA']);

    $this->actingAs($this->user)->get('/customers')->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Index')
        ->has('customers.data', 30)
        ->where('customers.total', 36));

    $this->actingAs($this->user)->get('/customers?q=grafica perez')->assertInertia(fn (Assert $page) => $page
        ->has('customers.data', 1)
        ->where('customers.data.0.id', $this->customer->id));

    $this->actingAs($this->user)->get('/customers?q=2011111')->assertInertia(fn (Assert $page) => $page->has('customers.data', 1));
});

test('the record shows what the customer bought and what they owe', function () {
    issuedTo($this->customer, 1, ['total' => 118]);
    issuedTo($this->customer, 2, ['total' => 1000, 'payment_method' => 'credito', 'installments' => [
        ['amount' => 1000, 'due_date' => CarbonImmutable::now(config('app.timezone'))->subDay()->toDateString()],
    ]]);
    issuedTo($this->customer, 3, ['total' => 500, 'sunat_status' => 'rejected']);
    issuedTo($this->customer, 4, ['total' => 100, 'currency' => 'USD', 'exchange_rate' => 3.5]);

    $this->actingAs($this->user)->get('/customers')->assertInertia(fn (Assert $page) => $page
        ->where('customers.data.0.owes', true)
        ->where('customers.data.0.invoices_count', 4));

    $this->actingAs($this->user)->get("/customers/{$this->customer->id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Customers/Show')
        ->where('stats.documents', 3)
        ->where('stats.billed', 1468) // 118 + 1000 + 100 × 3.5; the rejected one does not count
        ->has('debts', 1)
        ->where('debtTotals.0.outstanding', 1000)
        ->where('debtTotals.0.overdue', 1000)
        ->where('identityLocked', true)
        ->has('documents.data', 4));
});

test('contact details can be corrected, but not the RUC once documents were issued', function () {
    $this->actingAs($this->user)->patch("/customers/{$this->customer->id}", [
        'doc_type' => '6', 'doc_number' => '20999999999', 'name' => 'GRAFICA PEREZ SAC',
    ])->assertSessionHasNoErrors();
    expect($this->customer->fresh()->doc_number)->toBe('20999999999');

    issuedTo($this->customer->fresh(), 1);

    $this->actingAs($this->user)->patch("/customers/{$this->customer->id}", [
        'doc_type' => '6', 'doc_number' => '20888888888', 'name' => 'GRAFICA PEREZ SAC',
    ])->assertSessionHasErrors('doc_number');

    $this->actingAs($this->user)->patch("/customers/{$this->customer->id}", [
        'doc_type' => '6', 'doc_number' => '20999999999', 'name' => 'GRAFICA PEREZ E.I.R.L.', 'phone' => '987654321',
    ])->assertSessionHasNoErrors();

    expect($this->customer->fresh()->name)->toBe('GRAFICA PEREZ E.I.R.L.')
        ->and(AuditLog::where('action', 'customer.updated')->count())->toBe(2);
});

test('a customer cannot take a document already used by another one, nor be seen by other companies', function () {
    $twin = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '6', 'doc_number' => '20222222222']);
    $this->actingAs($this->user)->patch("/customers/{$twin->id}", ['doc_type' => '6', 'doc_number' => '20111111111', 'name' => 'X'])
        ->assertSessionHasErrors('doc_number');

    $stranger = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $this->actingAs($stranger)->get("/customers/{$this->customer->id}")->assertNotFound();
    $this->actingAs($stranger)->patch("/customers/{$this->customer->id}", ['doc_type' => '6', 'doc_number' => '20111111111', 'name' => 'HACK'])->assertNotFound();
});

test('issuing from the record starts the form with that customer', function () {
    $this->actingAs($this->user)->get("/invoices/create?customer={$this->customer->id}")->assertInertia(fn (Assert $page) => $page
        ->where('prefill.customer_id', $this->customer->id)
        ->where('prefill.doc_type', '01'));
});
