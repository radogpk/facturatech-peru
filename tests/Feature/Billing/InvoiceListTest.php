<?php

use App\Http\Controllers\Billing\InvoiceController;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc']);
    $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    $this->acme = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Imprentas Acme SAC', 'doc_type' => '6', 'doc_number' => '20601234567']);
    $this->juan = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'Juan Pérez', 'doc_type' => '1', 'doc_number' => '45678912']);
});

function listedInvoice(Company $company, Customer $customer, int $number, array $overrides = []): Invoice
{
    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => $number,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
        'hash_cpe' => 'HASH',
        'qr_payload' => 'QR',
        'xml_path' => "cpe/{$company->id}/F001-{$number}.xml",
        'sunat_status' => 'accepted',
        'public_token' => Str::random(48),
    ], $overrides));
}

test('the document list is paginated in the database, newest first', function () {
    foreach (range(1, InvoiceController::PER_PAGE + 5) as $number) {
        listedInvoice($this->company, $this->acme, $number);
    }

    $this->actingAs($this->user)->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('invoices.data', InvoiceController::PER_PAGE)
            ->where('invoices.total', InvoiceController::PER_PAGE + 5)
            ->where('invoices.data.0.number', InvoiceController::PER_PAGE + 5)
            ->where('filters', ['q' => '', 'status' => 'all']));

    $this->actingAs($this->user)->get('/invoices?page=2')
        ->assertInertia(fn (Assert $page) => $page->has('invoices.data', 5)->where('invoices.data.4.number', 1));
});

test('the document list searches by number, customer name and RUC/DNI', function () {
    listedInvoice($this->company, $this->acme, 7);
    listedInvoice($this->company, $this->acme, 70);
    listedInvoice($this->company, $this->juan, 8, ['doc_type' => '03', 'series' => 'B001']);

    $numbers = fn (string $query) => collect($this->actingAs($this->user)->get('/invoices?q='.urlencode($query))->viewData('page')['props']['invoices']['data'])
        ->map(fn ($invoice) => "{$invoice['series']}-{$invoice['number']}")->sort()->values()->all();

    expect($numbers('F001-7'))->toBe(['F001-7'])
        ->and($numbers('f001-000070'))->toBe(['F001-70'])
        ->and($numbers('B001'))->toBe(['B001-8'])
        ->and($numbers('acme'))->toBe(['F001-7', 'F001-70'])
        ->and($numbers('PÉREZ'))->toBe(['B001-8'])
        ->and($numbers('juan perez'))->toBe(['B001-8'])
        ->and($numbers('2060123'))->toBe(['F001-7', 'F001-70'])
        ->and($numbers('8'))->toBe(['B001-8'])
        ->and($numbers('nadie'))->toBe([]);
});

test('the document list filters by SUNAT status and never shows another company', function () {
    listedInvoice($this->company, $this->acme, 1, ['sunat_status' => 'accepted']);
    listedInvoice($this->company, $this->acme, 2, ['sunat_status' => 'pending_send']);
    listedInvoice($this->company, $this->acme, 3, ['sunat_status' => 'rejected']);

    $other = Company::factory()->create();
    listedInvoice($other, Customer::factory()->create(['company_id' => $other->id, 'name' => 'Imprentas Acme SAC']), 9, ['sunat_status' => 'rejected']);

    $this->actingAs($this->user)->get('/invoices?status=attention')
        ->assertInertia(fn (Assert $page) => $page
            ->has('invoices.data', 1)
            ->where('invoices.data.0.number', 3)
            ->where('filters.status', 'attention'));

    $this->actingAs($this->user)->get('/invoices?status=queued&q=acme')
        ->assertInertia(fn (Assert $page) => $page->has('invoices.data', 1)->where('invoices.data.0.number', 2));

    $this->actingAs($this->user)->get('/invoices?status=whatever')
        ->assertInertia(fn (Assert $page) => $page->has('invoices.data', 3)->where('filters.status', 'all'));
});
