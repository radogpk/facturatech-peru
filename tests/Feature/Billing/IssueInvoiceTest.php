<?php

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\Series;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    app()->instance(SunatGatewayInterface::class, new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<Invoice>signed</Invoice>', 'HASH123', "{$company->ruc}|{$payload['doc_type']}|{$payload['series']}|{$payload['number']}|HASH123");
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
    });
});

test('synchronous issuance assigns sequential correlative, saves XML, sets deadline, and dispatches job', function () {
    $company = Company::factory()->create([
        'cta_detraccion' => '00-000-999',
        'cdt_pem_path' => 'tenants/test/cert.pem',
    ]);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $quotation = Quotation::create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'code' => 'COT-0001',
        'valid_until' => now()->addDays(7)->toDateString(),
        'currency' => 'PEN',
        'subtotal' => 847.46,
        'igv' => 152.54,
        'total' => 1000.00,
        'status' => 'sent',
        'public_token' => 'quot-tok-1',
    ]);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $customer->id,
        'quotation_id' => $quotation->id,
        'items' => [
            [
                'unit_code' => 'ZZ',
                'description' => 'Servicio mantenimiento preventivo',
                'quantity' => 1,
                'unit_price' => 1000.00,
                'igv_type' => '10',
                'is_detraction_eligible' => true,
                'detraction_code' => '020',
            ],
        ],
    ])->assertRedirect();

    $invoice = Invoice::firstOrFail();
    expect($invoice->series)->toBe('F001')
        ->and($invoice->number)->toBe(1)
        ->and($invoice->sunat_status)->toBe('pending_send')
        ->and($invoice->operation_type)->toBe('1001')
        ->and((float) $invoice->detraction_amount)->toBe(120.00)
        ->and($invoice->items)->toHaveCount(1)
        ->and($quotation->fresh()->status)->toBe('invoiced');

    Storage::disk('local')->assertExists($invoice->xml_path);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $invoice->id);
});

test('boleta above 700 rejects generic doc_type 0', function () {
    $company = Company::factory()->create(['cdt_pem_path' => 'tenants/test/cert.pem']);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '03', 'prefix' => 'B001', 'current_number' => 0]);
    $genericCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $genericCustomer->id,
        'items' => [
            ['unit_code' => 'NIU', 'description' => 'Monitor 27', 'quantity' => 1, 'unit_price' => 700.01, 'igv_type' => '10', 'is_detraction_eligible' => false],
        ],
    ])->assertSessionHasErrors('customer_id');
});

test('factura rejects customer without RUC and detraction requires cta_detraccion', function () {
    $company = Company::factory()->create([
        'cta_detraccion' => null,
        'cdt_pem_path' => 'tenants/test/cert.pem',
    ]);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);

    $dniCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '12345678']);
    $rucCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $dniCustomer->id,
        'items' => [
            ['unit_code' => 'NIU', 'description' => 'Mouse', 'quantity' => 1, 'unit_price' => 50.00, 'igv_type' => '10'],
        ],
    ])->assertSessionHasErrors('customer_id');

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $rucCustomer->id,
        'items' => [
            ['unit_code' => 'ZZ', 'description' => 'Soporte técnico', 'quantity' => 1, 'unit_price' => 800.00, 'igv_type' => '10', 'is_detraction_eligible' => true, 'detraction_code' => '020'],
        ],
    ])->assertSessionHasErrors('cta_detraccion');
});

test('credit note cannot be emitted while parent invoice is pending_send', function () {
    $company = Company::factory()->create(['cdt_pem_path' => 'tenants/test/cert.pem']);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 1]);
    Series::create(['company_id' => $company->id, 'doc_type' => '07', 'prefix' => 'FC01', 'current_number' => 0]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $parent = Invoice::create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '01', 'series' => 'F001', 'number' => 1,
        'issue_date' => '2026-12-01', 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'pending_send', 'public_token' => 'tok1',
    ]);

    $this->actingAs($user)->post("/invoices/{$parent->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'ANULACION DE LA OPERACION',
    ])->assertSessionHasErrors('related_invoice_id');
});

test('credit note can be emitted for accepted boleta using BC01 series and enforces tenant isolation and configured middleware', function () {
    $this->withoutVite();

    $unconfigured = Company::factory()->create(['cdt_pem_path' => null]);
    $unconfiguredUser = User::factory()->create(['company_id' => $unconfigured->id]);
    $this->actingAs($unconfiguredUser)->get('/invoices')->assertRedirect('/settings/company');

    $companyA = Company::factory()->create(['cdt_pem_path' => 'tenants/a/cert.pem']);
    $companyB = Company::factory()->create(['cdt_pem_path' => 'tenants/b/cert.pem']);
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA);
    Series::create(['company_id' => $companyA->id, 'doc_type' => '07', 'prefix' => 'BC01', 'current_number' => 0]);
    $customerA = Customer::factory()->create(['company_id' => $companyA->id, 'doc_type' => '1', 'doc_number' => '12345678']);

    $parent = Invoice::create([
        'company_id' => $companyA->id, 'customer_id' => $customerA->id, 'doc_type' => '03', 'series' => 'B001', 'number' => 5,
        'issue_date' => '2026-12-01', 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'b.xml',
        'sunat_status' => 'accepted', 'public_token' => 'tok-boleta-1',
    ]);
    $parent->items()->create([
        'unit_code' => 'NIU',
        'description' => 'Teclado Mecánico',
        'quantity' => 1,
        'unit_value' => 100.00,
        'unit_price' => 118.00,
        'igv_type' => '10',
        'igv_amount' => 18.00,
        'line_total' => 118.00,
        'is_detraction_eligible' => false,
    ]);

    $this->actingAs($userB)->get("/invoices/{$parent->id}")->assertNotFound();
    $this->actingAs($userB)->post("/invoices/{$parent->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'ANULACION DE LA OPERACION',
    ])->assertNotFound();

    $this->actingAs($userA)->post("/invoices/{$parent->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'ANULACION DE LA OPERACION',
    ])->assertRedirect();

    $creditNote = Invoice::where('doc_type', '07')->firstOrFail();
    expect($creditNote->series)->toBe('BC01')
        ->and($creditNote->number)->toBe(1)
        ->and($creditNote->related_invoice_id)->toBe($parent->id)
        ->and($creditNote->sunat_status)->toBe('pending_send')
        ->and($creditNote->items)->toHaveCount(1);

    $this->actingAs($userA)->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Invoices/Index', false)->has('invoices.data', 2));

    $this->actingAs($userA)->get("/invoices/{$creditNote->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Invoices/Show', false)->where('invoice.id', $creditNote->id));

    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);

    $this->actingAs($userA)->post("/invoices/{$creditNote->id}/retry")->assertRedirect();
    Queue::assertPushed(SendInvoiceToSunatJob::class, 2);
});

test('credit note cannot reference another credit note and factura credit note uses FC01 with 3-day deadline vs 7-day boleta deadline', function () {
    $this->travelTo(now()->startOfSecond());

    $company = Company::factory()->create(['cdt_pem_path' => 'tenants/test/cert.pem']);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    Series::create(['company_id' => $company->id, 'doc_type' => '03', 'prefix' => 'B001', 'current_number' => 0]);
    Series::create(['company_id' => $company->id, 'doc_type' => '07', 'prefix' => 'FC01', 'current_number' => 0]);
    Series::create(['company_id' => $company->id, 'doc_type' => '07', 'prefix' => 'BC01', 'current_number' => 0]);

    $rucCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);
    $dniCustomer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '12345678']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $rucCustomer->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Laptop', 'quantity' => 1, 'unit_price' => 500.00, 'igv_type' => '10']],
    ])->assertRedirect();

    $factura = Invoice::where('series', 'F001')->firstOrFail();
    expect($factura->sunat_deadline_at->format('Y-m-d H:i:s'))
        ->toBe(now()->addDays(3)->endOfDay()->format('Y-m-d H:i:s'));

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $dniCustomer->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Mouse', 'quantity' => 1, 'unit_price' => 80.00, 'igv_type' => '10']],
    ])->assertRedirect();

    $boleta = Invoice::where('series', 'B001')->firstOrFail();
    expect($boleta->sunat_deadline_at->format('Y-m-d H:i:s'))
        ->toBe(now()->addDays(5)->endOfDay()->format('Y-m-d H:i:s'));

    $factura->update(['sunat_status' => 'accepted']);

    $this->actingAs($user)->post("/invoices/{$factura->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'ANULACION DE LA OPERACION',
    ])->assertRedirect();

    $facturaCreditNote = Invoice::where('series', 'FC01')->firstOrFail();
    expect($facturaCreditNote->sunat_deadline_at->format('Y-m-d H:i:s'))
        ->toBe(now()->addDays(3)->endOfDay()->format('Y-m-d H:i:s'));

    $facturaCreditNote->update(['sunat_status' => 'accepted']);

    $this->actingAs($user)->post("/invoices/{$facturaCreditNote->id}/credit-notes", [
        'reason_code' => '01',
        'reason_desc' => 'INTENTO NC SOBRE NC',
    ])->assertSessionHasErrors('related_invoice_id');
});

test('a second credit note on the same invoice is rejected until the first one is rejected by SUNAT', function () {
    $this->withoutVite();

    $company = Company::factory()->create(['cdt_pem_path' => 'tenants/test/cert.pem']);
    $user = User::factory()->create(['company_id' => $company->id]);
    Series::create(['company_id' => $company->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    Series::create(['company_id' => $company->id, 'doc_type' => '07', 'prefix' => 'FC01', 'current_number' => 0]);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20555555555']);

    $this->actingAs($user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $customer->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Laptop', 'quantity' => 1, 'unit_price' => 500.00, 'igv_type' => '10']],
    ])->assertRedirect();

    $factura = Invoice::where('series', 'F001')->firstOrFail();
    $factura->update(['sunat_status' => 'accepted']);

    $payload = ['reason_code' => '01', 'reason_desc' => 'ANULACION DE LA OPERACION'];

    $this->actingAs($user)->post("/invoices/{$factura->id}/credit-notes", $payload)->assertRedirect();
    $firstCreditNote = Invoice::where('series', 'FC01')->sole();

    // Still pending at SUNAT: a duplicate must be blocked and no correlative consumed.
    $this->actingAs($user)->post("/invoices/{$factura->id}/credit-notes", $payload)
        ->assertSessionHasErrors('related_invoice_id');
    expect(Invoice::where('series', 'FC01')->count())->toBe(1)
        ->and(Series::where('prefix', 'FC01')->value('current_number'))->toBe(1);

    $this->actingAs($user)->get("/invoices/{$factura->id}")
        ->assertInertia(fn (Assert $page) => $page->where('creditNotes.0.id', $firstCreditNote->id)->where('creditBalance.can_issue_full', false)->where('creditBalance.can_issue_partial', false));

    // Once SUNAT rejects the first credit note, a new one can be issued.
    $firstCreditNote->update(['sunat_status' => 'rejected']);

    $this->actingAs($user)->get("/invoices/{$factura->id}")
        ->assertInertia(fn (Assert $page) => $page->has('creditNotes', 0)->where('creditBalance.can_issue_full', true));

    $this->actingAs($user)->post("/invoices/{$factura->id}/credit-notes", $payload)->assertRedirect();
    expect(Invoice::where('series', 'FC01')->count())->toBe(2);
});

test('issue invoice action rejects cross-tenant quotationId and serviceOrderId at domain boundary', function () {
    $companyA = Company::factory()->create(['cdt_pem_path' => 'tenants/a/cert.pem']);
    $companyB = Company::factory()->create(['cdt_pem_path' => 'tenants/b/cert.pem']);

    Series::withoutGlobalScopes()->create(['company_id' => $companyA->id, 'doc_type' => '01', 'prefix' => 'F001', 'current_number' => 0]);
    $customerA = Customer::factory()->create(['company_id' => $companyA->id, 'doc_type' => '6', 'doc_number' => '20555555555']);
    $customerB = Customer::factory()->create(['company_id' => $companyB->id, 'doc_type' => '6', 'doc_number' => '20666666666']);

    $orderB = ServiceOrder::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'customer_id' => $customerB->id,
        'code' => 'OS-0001',
        'device_type' => 'Laptop',
        'brand_model' => 'HP',
        'problem_description' => 'Teclado',
        'status' => 'received',
        'estimated_total' => 100,
        'received_at' => now(),
    ]);

    $quotationB = Quotation::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'customer_id' => $customerB->id,
        'code' => 'COT-0001',
        'valid_until' => '2026-12-31',
        'currency' => 'PEN',
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100.00,
        'status' => 'sent',
        'public_token' => 'tok-cross-quot',
    ]);

    $action = app(IssueInvoiceAction::class);
    $line = new InvoiceLineDto(null, 'NIU', 'Producto', 1, 100.00, '10');

    expect(fn () => $action->execute($companyA, new InvoiceInputDto(
        docType: '01',
        customerId: $customerA->id,
        items: [$line],
        quotationId: $quotationB->id,
    )))->toThrow(ValidationException::class);

    expect(fn () => $action->execute($companyA, new InvoiceInputDto(
        docType: '01',
        customerId: $customerA->id,
        items: [$line],
        serviceOrderId: $orderB->id,
    )))->toThrow(ValidationException::class);
});
