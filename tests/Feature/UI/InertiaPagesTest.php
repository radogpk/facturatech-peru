<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('dashboard renders sunat traffic light counters for configured company', function () {
    $company = Company::factory()->create([
        'cdt_pem_path' => 'tenants/1/cert.pem',
        'cdt_expires_at' => now()->addDays(15),
        'sunat_sol_user' => 'MODDATOS',
    ]);
    $user = User::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create(['company_id' => $company->id]);

    Invoice::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'issued_at' => now()->subHours(50),
        'sunat_deadline_at' => now()->addDay(),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH1',
        'qr_payload' => 'QR1',
        'xml_path' => 'cpe/1.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-dash-1',
    ]);

    Invoice::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '03',
        'series' => 'B001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 50.00,
        'igv' => 9.00,
        'total' => 59.00,
        'hash_cpe' => 'HASH2',
        'qr_payload' => 'QR2',
        'xml_path' => 'cpe/2.xml',
        'sunat_status' => 'rejected',
        'public_token' => 'tok-dash-2',
    ]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('counters.pending_send', 1)
            ->where('counters.alert_over_48h', 1)
            ->where('counters.rejected', 1)
            ->where('cdtExpiringSoon', true)
            ->has('cdtExpiresAt')
            ->has('recentInvoices', 2)
        );
});

test('dashboard handles user without company safely', function () {
    $user = User::factory()->create(['company_id' => null]);

    $this->actingAs($user)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('counters.pending_send', 0)
            ->where('counters.alert_over_48h', 0)
            ->where('counters.rejected', 0)
            ->where('cdtExpiringSoon', false)
            ->where('cdtExpiresAt', null)
            ->has('recentInvoices', 0)
        );
});

test('authenticated operational and catalog pages render expected Inertia components', function () {
    $company = Company::factory()->create([
        'cdt_pem_path' => 'tenants/1/cert.pem',
        'sunat_sol_user' => 'MODDATOS',
    ]);
    $user = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);
    $item = Item::factory()->create(['company_id' => $company->id]);

    $invoice = Invoice::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH-UI',
        'qr_payload' => 'QR-UI',
        'xml_path' => 'cpe/ui.xml',
        'sunat_status' => 'accepted',
        'public_token' => 'tok-ui-inv-1',
    ]);
    $invoice->items()->create([
        'item_id' => $item->id,
        'unit_code' => 'NIU',
        'description' => 'Laptop Pro',
        'quantity' => 1,
        'unit_value' => 100.00,
        'unit_price' => 118.00,
        'igv_type' => '10',
        'igv_amount' => 18.00,
        'line_total' => 118.00,
    ]);

    $quotation = Quotation::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'code' => 'COT-0001',
        'valid_until' => now()->addDays(7)->toDateString(),
        'currency' => 'PEN',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'status' => 'sent',
        'public_token' => 'tok-ui-quot-1',
    ]);
    $quotation->items()->create([
        'item_id' => $item->id,
        'unit_code' => 'NIU',
        'description' => 'Laptop Pro',
        'quantity' => 1,
        'unit_price' => 118.00,
        'igv_type' => '10',
        'line_total' => 118.00,
    ]);

    $this->actingAs($user)
        ->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Index')
            ->has('invoices.data', 1)
            ->where('invoices.data.0.issue_date', now()->toDateString())
        );

    $this->actingAs($user)
        ->get('/invoices/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Create')
            ->has('customers', 1)
            ->has('items', 1)
        );

    $this->actingAs($user)
        ->get("/invoices/{$invoice->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Show')
            ->where('invoice.id', $invoice->id)
            ->has('invoice.customer')
            ->has('invoice.items', 1)
        );

    $this->actingAs($user)
        ->get('/quotations')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Index')
            ->has('quotations', 1)
            ->where('quotations.0.valid_until', now()->addDays(7)->toDateString())
        );

    $this->actingAs($user)
        ->get('/quotations/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Create')
            ->has('customers', 1)
            ->has('items', 1)
        );

    $this->actingAs($user)
        ->get("/quotations/{$quotation->id}/convert")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Create')
            ->where('prefill.quotation_id', $quotation->id)
            ->has('customers', 1)
            ->has('items', 1)
        );

    $this->actingAs($user)
        ->get('/service-orders')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('ServiceOrders/Index')->has('orders', 0));

    $this->actingAs($user)
        ->get('/service-orders/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('ServiceOrders/Form')
            ->has('customers', 1)
        );

    $this->actingAs($user)
        ->get('/customers')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Customers/Index')->has('customers.data', 1));

    $this->actingAs($user)
        ->get('/items')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Items/Index')->has('items', 1));

    $this->actingAs($user)
        ->get('/settings/company')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Company')
            ->where('company.ruc', $company->ruc)
        );
});

test('public invoice portal renders Public/InvoiceView with whitelisted props', function () {
    Storage::fake('local');

    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'razon_social' => 'TECH STORE SAC',
        'sunat_sol_user' => 'SECRETUSER',
        'sunat_sol_pass_enc' => 'SECRETPASS',
        'cdt_pem_path' => 'tenants/secret/cert.pem',
    ]);
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'doc_type' => '6',
        'doc_number' => '20100000001',
        'name' => 'CLIENTE PORTAL SAC',
    ]);

    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 10,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH-PUB',
        'qr_payload' => 'QR-PUB',
        'xml_path' => 'cpe/pub.xml',
        'sunat_status' => 'accepted',
        'public_token' => 'tok-ui-public-1',
    ]);
    $invoice->items()->create([
        'unit_code' => 'NIU',
        'description' => 'Monitor 27',
        'quantity' => 1,
        'unit_value' => 100.00,
        'unit_price' => 118.00,
        'igv_type' => '10',
        'igv_amount' => 18.00,
        'line_total' => 118.00,
    ]);

    $this->get('/p/tok-ui-public-1')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Public/InvoiceView')
            ->where('invoice.series', 'F001')
            ->where('invoice.company.ruc', '20600123456')
            ->where('cdrReady', false)
            ->missing('invoice.company.sunat_sol_user')
            ->missing('invoice.company.sunat_sol_pass_enc')
            ->missing('invoice.company.cdt_pem_path')
            ->has('invoice.items', 1)
        );
});

test('inertia config enforces lowercase resources/js/pages path for case-sensitive environments', function () {
    expect(config('inertia.ensure_pages_exist'))->toBeFalse()
        ->and(config('inertia.testing.ensure_pages_exist'))->toBeTrue()
        ->and(config('inertia.testing.page_paths'))->toBe([resource_path('js/pages')])
        ->and(config('inertia.page_paths'))->toBe([resource_path('js/pages')]);
});
