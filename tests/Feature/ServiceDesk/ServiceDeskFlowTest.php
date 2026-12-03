<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\ServiceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('tech store creates service order, advances status, and creates quotation', function () {
    $user = User::factory()->create();
    $customer = Customer::factory()->create(['company_id' => $user->company_id]);
    $serviceItem = Item::factory()->create([
        'company_id' => $user->company_id,
        'type' => 'service',
        'unit_code' => 'ZZ',
        'price_pen' => 800.00,
        'is_detraction_eligible' => true,
        'detraction_code' => '020',
    ]);

    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'brand_model' => 'Lenovo ThinkPad T14',
            'serial_number' => 'SN-998877',
            'problem_description' => 'No enciende tras corte de luz',
            'estimated_total' => 800.00,
        ])
        ->assertRedirect('/service-orders');

    $order = ServiceOrder::firstOrFail();
    expect($order->code)->toBe('OS-0001')
        ->and($order->status)->toBe('received')
        ->and($order->received_at)->not->toBeNull();

    $this->actingAs($user)
        ->patch("/service-orders/{$order->id}/status", [
            'status' => 'received',
            'diagnosis' => 'Diagnóstico preliminar en revisión',
        ])
        ->assertRedirect();

    expect($order->fresh()->status)->toBe('received')
        ->and($order->fresh()->diagnosis)->toBe('Diagnóstico preliminar en revisión');

    $this->actingAs($user)
        ->patch("/service-orders/{$order->id}/status", [
            'status' => 'ready',
            'diagnosis' => 'Cambio de placa y mantenimiento general',
        ])
        ->assertRedirect();

    expect($order->fresh()->status)->toBe('ready')
        ->and($order->fresh()->diagnosis)->toBe('Cambio de placa y mantenimiento general')
        ->and($order->fresh()->delivered_at)->toBeNull();

    $this->actingAs($user)
        ->patch("/service-orders/{$order->id}/status", [
            'status' => 'delivered',
        ])
        ->assertRedirect();

    expect($order->fresh()->status)->toBe('delivered')
        ->and($order->fresh()->diagnosis)->toBe('Cambio de placa y mantenimiento general')
        ->and($order->fresh()->delivered_at)->not->toBeNull();

    $this->actingAs($user)
        ->post('/quotations', [
            'customer_id' => $customer->id,
            'service_order_id' => $order->id,
            'valid_until' => now()->addDays(7)->toDateString(),
            'items' => [
                [
                    'item_id' => $serviceItem->id,
                    'unit_code' => 'ZZ',
                    'description' => 'Cambio de placa y mantenimiento',
                    'quantity' => 1,
                    'unit_price' => 800.00,
                    'igv_type' => '10',
                    'is_detraction_eligible' => true,
                    'detraction_code' => '020',
                ],
            ],
        ])
        ->assertRedirect('/quotations');

    $quote = Quotation::firstOrFail();
    expect($quote->code)->toBe('COT-0001')
        ->and((float) $quote->subtotal)->toBe(677.97)
        ->and((float) $quote->igv)->toBe(122.03)
        ->and((float) $quote->total)->toBe(800.00)
        ->and($quote->status)->toBe('sent')
        ->and($quote->public_token)->not->toBeEmpty()
        ->and($quote->items)->toHaveCount(1);
});

test('user cannot attach customer from another tenant to a service order', function () {
    $userA = User::factory()->create(['company_id' => Company::factory()->create()->id]);
    $companyB = Company::factory()->create();
    $customerB = Customer::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA)
        ->postJson('/service-orders', [
            'customer_id' => $customerB->id,
            'device_type' => 'PC',
            'brand_model' => 'Custom',
            'problem_description' => 'Falla fuente',
            'estimated_total' => 120.00,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['customer_id']);
});

test('user cannot attach cross-tenant customer, service order, or item to a quotation', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);

    $customerA = Customer::factory()->create(['company_id' => $companyA->id]);
    $customerB = Customer::factory()->create(['company_id' => $companyB->id]);
    $itemB = Item::factory()->create(['company_id' => $companyB->id]);
    $orderB = ServiceOrder::create([
        'company_id' => $companyB->id,
        'customer_id' => $customerB->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'Dell XPS',
        'problem_description' => 'Pantalla rota',
        'status' => 'received',
        'estimated_total' => 500.00,
        'received_at' => now(),
    ]);

    $this->actingAs($userA)
        ->postJson('/quotations', [
            'customer_id' => $customerB->id,
            'service_order_id' => $orderB->id,
            'valid_until' => now()->addDays(5)->toDateString(),
            'items' => [
                [
                    'item_id' => $itemB->id,
                    'unit_code' => 'NIU',
                    'description' => 'Repuesto',
                    'quantity' => 1,
                    'unit_price' => 100.00,
                    'igv_type' => '10',
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['customer_id', 'service_order_id', 'items.0.item_id']);

    $this->actingAs($userA)
        ->postJson('/quotations', [
            'customer_id' => $customerA->id,
            'service_order_id' => $orderB->id,
            'valid_until' => now()->addDays(5)->toDateString(),
            'items' => [
                [
                    'item_id' => $itemB->id,
                    'unit_code' => 'NIU',
                    'description' => 'Repuesto',
                    'quantity' => 1,
                    'unit_price' => 100.00,
                    'igv_type' => '10',
                ],
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['service_order_id', 'items.0.item_id']);
});

test('quotation converts to prefilled invoice or boleta and enforces tenant isolation on routes', function () {
    $this->withoutVite();

    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $rucCustomer = Customer::factory()->create([
        'company_id' => $companyA->id,
        'doc_type' => '6',
        'doc_number' => '20111111111',
    ]);
    $dniCustomer = Customer::factory()->create([
        'company_id' => $companyA->id,
        'doc_type' => '1',
        'doc_number' => '12345678',
    ]);

    $this->actingAs($userA)
        ->post('/quotations', [
            'customer_id' => $rucCustomer->id,
            'valid_until' => now()->addDays(7)->toDateString(),
            'items' => [
                [
                    'unit_code' => 'NIU',
                    'description' => 'Disco SSD 1TB',
                    'quantity' => 2,
                    'unit_price' => 250.00,
                    'igv_type' => '10',
                ],
                [
                    'unit_code' => 'ZZ',
                    'description' => 'Instalación exonerada',
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'igv_type' => '20',
                ],
            ],
        ])
        ->assertRedirect('/quotations');

    $rucQuote = Quotation::where('customer_id', $rucCustomer->id)->firstOrFail();
    expect((float) $rucQuote->subtotal)->toBe(473.73)
        ->and((float) $rucQuote->igv)->toBe(76.27)
        ->and((float) $rucQuote->total)->toBe(550.00);

    $this->actingAs($userA)
        ->get("/quotations/{$rucQuote->id}/convert")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Create', false)
            ->where('prefill.doc_type', '01')
            ->where('prefill.customer_id', $rucCustomer->id)
            ->where('prefill.quotation_id', $rucQuote->id)
            ->has('prefill.items', 2)
        );

    $this->actingAs($userA)
        ->post('/quotations', [
            'customer_id' => $dniCustomer->id,
            'valid_until' => now()->addDays(7)->toDateString(),
            'items' => [
                [
                    'unit_code' => 'ZZ',
                    'description' => 'Diagnóstico',
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'igv_type' => '10',
                ],
            ],
        ])
        ->assertRedirect('/quotations');

    $dniQuote = Quotation::where('customer_id', $dniCustomer->id)->firstOrFail();

    $this->actingAs($userA)
        ->get("/quotations/{$dniQuote->id}/convert")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Create', false)
            ->where('prefill.doc_type', '03')
            ->where('prefill.customer_id', $dniCustomer->id)
            ->where('prefill.quotation_id', $dniQuote->id)
        );

    $this->actingAs($userB)
        ->get("/quotations/{$rucQuote->id}/convert")
        ->assertNotFound();

    $this->actingAs($userA)
        ->get('/service-orders')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('ServiceOrders/Index', false)
            ->has('orders', 0)
        );

    $this->actingAs($userA)
        ->get('/quotations')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Index', false)
            ->has('quotations', 2)
        );

    $orderA = ServiceOrder::create([
        'company_id' => $companyA->id,
        'customer_id' => $rucCustomer->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'HP EliteBook',
        'problem_description' => 'Teclado',
        'status' => 'received',
        'estimated_total' => 200.00,
        'received_at' => now(),
    ]);

    $this->actingAs($userB)
        ->patch("/service-orders/{$orderA->id}/status", ['status' => 'ready'])
        ->assertNotFound();
});

test('service order and quotation codes remain sequential across deletions and preserve delivered_at', function () {
    $user = User::factory()->create();
    $customer = Customer::factory()->create(['company_id' => $user->company_id]);

    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'brand_model' => 'Dell Latitude',
            'problem_description' => 'Batería',
            'estimated_total' => 250.00,
        ])
        ->assertRedirect('/service-orders');

    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'PC',
            'brand_model' => 'Custom',
            'problem_description' => 'Fuente',
            'estimated_total' => 300.00,
        ])
        ->assertRedirect('/service-orders');

    $firstOrder = ServiceOrder::where('code', 'OS-0001')->firstOrFail();
    $secondOrder = ServiceOrder::where('code', 'OS-0002')->firstOrFail();

    $firstOrder->delete();

    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'Monitor',
            'brand_model' => 'LG 27',
            'problem_description' => 'No da imagen',
            'estimated_total' => 180.00,
        ])
        ->assertRedirect('/service-orders');

    expect(ServiceOrder::where('code', 'OS-0003')->exists())->toBeTrue();

    $originalDeliveredAt = now()->subDay()->startOfSecond();
    $secondOrder->update([
        'status' => 'delivered',
        'delivered_at' => $originalDeliveredAt,
    ]);

    $this->actingAs($user)
        ->patch("/service-orders/{$secondOrder->id}/status", [
            'status' => 'delivered',
            'diagnosis' => 'Fuente reemplazada',
        ])
        ->assertRedirect();

    expect($secondOrder->fresh()->delivered_at->equalTo($originalDeliveredAt))->toBeTrue();

    $quotePayload = [
        'customer_id' => $customer->id,
        'valid_until' => now()->addDays(7)->toDateString(),
        'items' => [
            [
                'unit_code' => 'ZZ',
                'description' => 'Mantenimiento',
                'quantity' => 1,
                'unit_price' => 100.00,
                'igv_type' => '10',
            ],
        ],
    ];

    $this->actingAs($user)->post('/quotations', $quotePayload)->assertRedirect('/quotations');
    $this->actingAs($user)->post('/quotations', $quotePayload)->assertRedirect('/quotations');

    $firstQuote = Quotation::where('code', 'COT-0001')->firstOrFail();
    expect(Quotation::where('code', 'COT-0002')->exists())->toBeTrue();

    $firstQuote->delete();

    $this->actingAs($user)->post('/quotations', $quotePayload)->assertRedirect('/quotations');

    expect(Quotation::where('code', 'COT-0003')->exists())->toBeTrue();
});

test('quotation create prefills tenant service order and blocks re-converting invoiced quotations', function () {
    $this->withoutVite();

    $companyA = Company::factory()->create([
        'cdt_pem_path' => 'tenants/1/cert.pem',
        'sunat_sol_user' => 'MODDATOS',
    ]);
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $customerA = Customer::factory()->create(['company_id' => $companyA->id, 'doc_type' => '6', 'doc_number' => '20555555551']);
    $customerB = Customer::factory()->create(['company_id' => $companyB->id]);

    $orderA = ServiceOrder::create([
        'company_id' => $companyA->id,
        'customer_id' => $customerA->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'ASUS ROG',
        'problem_description' => 'No da video',
        'diagnosis' => 'Reballing GPU + pasta térmica',
        'status' => 'ready',
        'estimated_total' => 850.00,
        'received_at' => now(),
    ]);

    $orderB = ServiceOrder::create([
        'company_id' => $companyB->id,
        'customer_id' => $customerB->id,
        'code' => 'OS-0001',
        'device_type' => 'PC',
        'brand_model' => 'Otra',
        'problem_description' => 'Ajena',
        'status' => 'received',
        'estimated_total' => 100.00,
        'received_at' => now(),
    ]);

    $this->actingAs($userA)
        ->get("/quotations/create?service_order_id={$orderA->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Create', false)
            ->where('serviceOrderId', $orderA->id)
            ->where('prefillOrder.customer_id', $customerA->id)
            ->where('prefillOrder.estimated_total', 850)
        );

    $this->actingAs($userA)
        ->get("/quotations/create?service_order_id={$orderB->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Create', false)
            ->where('serviceOrderId', null)
            ->where('prefillOrder', null)
        );

    $invoicedQuote = Quotation::create([
        'company_id' => $companyA->id,
        'customer_id' => $customerA->id,
        'code' => 'COT-0099',
        'valid_until' => now()->addDays(7)->toDateString(),
        'currency' => 'PEN',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'status' => 'invoiced',
        'public_token' => 'tok-invoiced-quote',
    ]);

    $this->actingAs($userA)
        ->get("/quotations/{$invoicedQuote->id}/convert")
        ->assertRedirect('/quotations')
        ->assertSessionHas('error');
});
