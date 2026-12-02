<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\Series;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('authenticated tenant A cannot read or access tenant B records across all tenant models', function () {
    $companyA = Company::factory()->create(['ruc' => '20111111111']);
    $companyB = Company::factory()->create(['ruc' => '20222222222']);

    $userA = User::factory()->create(['company_id' => $companyA->id, 'role' => 'admin']);
    $userB = User::factory()->create(['company_id' => $companyB->id, 'role' => 'admin']);

    $this->actingAs($userA);
    Series::create(['doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customerA = Customer::create(['doc_type' => '6', 'doc_number' => '20333333333', 'name' => 'CLIENTE A SAC']);
    $itemA = Item::factory()->create(['code' => 'ITEM-A']);
    $orderA = ServiceOrder::create([
        'customer_id' => $customerA->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'ThinkPad',
        'problem_description' => 'No enciende',
        'status' => 'received',
        'estimated_total' => 100,
        'received_at' => now(),
    ]);
    $quotationA = Quotation::create([
        'customer_id' => $customerA->id,
        'service_order_id' => $orderA->id,
        'code' => 'COT-0001',
        'valid_until' => '2026-12-31',
        'currency' => 'PEN',
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100,
        'status' => 'sent',
        'public_token' => 'tok-q-a',
    ]);
    $invoiceA = Invoice::create([
        'customer_id' => $customerA->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100,
        'hash_cpe' => 'HASH-A',
        'qr_payload' => 'QR-A',
        'xml_path' => 'cpe/a.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-i-a',
    ]);

    $this->actingAs($userB);
    Series::create(['doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customerB = Customer::create(['doc_type' => '6', 'doc_number' => '20444444444', 'name' => 'CLIENTE B SAC']);
    $itemB = Item::factory()->create(['code' => 'ITEM-B']);
    $orderB = ServiceOrder::create([
        'customer_id' => $customerB->id,
        'code' => 'OS-0001',
        'device_type' => 'PC',
        'brand_model' => 'Desktop',
        'problem_description' => 'Fuente',
        'status' => 'received',
        'estimated_total' => 200,
        'received_at' => now(),
    ]);
    $quotationB = Quotation::create([
        'customer_id' => $customerB->id,
        'service_order_id' => $orderB->id,
        'code' => 'COT-0001',
        'valid_until' => '2026-12-31',
        'currency' => 'PEN',
        'subtotal' => 169.49,
        'igv' => 30.51,
        'total' => 200,
        'status' => 'sent',
        'public_token' => 'tok-q-b',
    ]);
    $invoiceB = Invoice::create([
        'customer_id' => $customerB->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 169.49,
        'igv' => 30.51,
        'total' => 200,
        'hash_cpe' => 'HASH-B',
        'qr_payload' => 'QR-B',
        'xml_path' => 'cpe/b.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-i-b',
    ]);

    $this->actingAs($userA);

    expect(Series::pluck('company_id')->all())->toBe([$companyA->id])
        ->and(Customer::pluck('id')->all())->toBe([$customerA->id])
        ->and(Item::pluck('id')->all())->toBe([$itemA->id])
        ->and(ServiceOrder::pluck('id')->all())->toBe([$orderA->id])
        ->and(Quotation::pluck('id')->all())->toBe([$quotationA->id])
        ->and(Invoice::pluck('id')->all())->toBe([$invoiceA->id]);

    expect(Series::find($companyB->series()->withoutGlobalScopes()->value('id')))->toBeNull()
        ->and(Customer::find($customerB->id))->toBeNull()
        ->and(Item::find($itemB->id))->toBeNull()
        ->and(ServiceOrder::find($orderB->id))->toBeNull()
        ->and(Quotation::find($quotationB->id))->toBeNull()
        ->and(Invoice::find($invoiceB->id))->toBeNull();
});

test('authenticated user with null company_id fails closed across all models and redirects on operational routes', function () {
    $company = Company::factory()->create(['ruc' => '20111111111']);
    $owner = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    $this->actingAs($owner);
    Series::create(['doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customer = Customer::create(['doc_type' => '6', 'doc_number' => '20333333333', 'name' => 'CLIENTE A SAC']);
    Item::factory()->create(['code' => 'ITEM-A']);
    $order = ServiceOrder::create([
        'customer_id' => $customer->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'ThinkPad',
        'problem_description' => 'No enciende',
        'status' => 'received',
        'estimated_total' => 100,
        'received_at' => now(),
    ]);
    Quotation::create([
        'customer_id' => $customer->id,
        'service_order_id' => $order->id,
        'code' => 'COT-0001',
        'valid_until' => '2026-12-31',
        'currency' => 'PEN',
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100,
        'status' => 'sent',
        'public_token' => 'tok-q-null-test',
    ]);
    Invoice::create([
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100,
        'hash_cpe' => 'HASH-A',
        'qr_payload' => 'QR-A',
        'xml_path' => 'cpe/a.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-i-null-test',
    ]);

    $unassigned = User::factory()->create(['company_id' => null]);
    $this->actingAs($unassigned);

    expect(Series::count())->toBe(0)
        ->and(Customer::count())->toBe(0)
        ->and(Item::count())->toBe(0)
        ->and(ServiceOrder::count())->toBe(0)
        ->and(Quotation::count())->toBe(0)
        ->and(Invoice::count())->toBe(0);

    foreach (['/customers', '/items', '/service-orders', '/quotations', '/invoices'] as $route) {
        $this->get($route)->assertRedirect('/settings/company');
    }

    $this->post('/customers', [
        'doc_type' => '6',
        'doc_number' => '20999999999',
        'name' => 'INTENTO SIN EMPRESA',
    ])->assertRedirect('/settings/company');

    $this->post('/items', [
        'type' => 'product',
        'code' => 'X-1',
        'name' => 'Producto',
        'unit_code' => 'NIU',
        'price_pen' => 10,
        'igv_type' => '10',
    ])->assertRedirect('/settings/company');
});

test('belongs to company overrides mass-assigned foreign company_id and company hides sensitive credentials', function () {
    $companyA = Company::factory()->create(['ruc' => '20111111111']);
    $companyB = Company::factory()->create([
        'ruc' => '20222222222',
        'sunat_sol_pass_enc' => 'MiClaveSecreta123',
        'cdt_pem_path' => 'tenants/secret/cert.pem',
    ]);

    $userA = User::factory()->create(['company_id' => $companyA->id, 'role' => 'admin']);
    $this->actingAs($userA);

    $customer = Customer::create([
        'company_id' => $companyB->id,
        'doc_type' => '6',
        'doc_number' => '20555555555',
        'name' => 'TEST MASS ASSIGN',
    ]);

    expect($customer->company_id)->toBe($companyA->id);

    $customer->update(['company_id' => $companyB->id, 'name' => 'UPDATED']);
    expect($customer->fresh()->company_id)->toBe($companyA->id);

    $raw = DB::table('companies')->where('id', $companyB->id)->value('sunat_sol_pass_enc');
    $serialized = $companyB->fresh()->toArray();

    expect($raw)->not->toBe('MiClaveSecreta123')
        ->and($companyB->fresh()->sunat_sol_pass_enc)->toBe('MiClaveSecreta123')
        ->and($serialized)->not->toHaveKey('sunat_sol_pass_enc')
        ->and($serialized)->not->toHaveKey('cdt_pem_path');
});
