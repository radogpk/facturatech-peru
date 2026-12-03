<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\ServiceOrder;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('complete end-to-end tech store workflow works from registration to invoice, portal, pdf, and credit note', function () {
    $this->withoutVite();
    Storage::fake('local');
    config()->set('queue.default', 'sync');

    expect(config('app.timezone'))->toBe('America/Lima')
        ->and(config('app.locale'))->toBe('es')
        ->and(config('app.name'))->toBe('FacturaTech Perú');

    $realGateway = new GreenterSunatGateway;
    $gatewaySpy = new class($realGateway) implements SunatGatewayInterface
    {
        public array $sentDocuments = [];

        public function __construct(private GreenterSunatGateway $realGateway) {}

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return $this->realGateway->buildAndSign($company, $payload);
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            $this->sentDocuments[] = $xmlFileNameWithoutExt;

            return new SunatSendResult(
                SunatSendOutcome::Accepted,
                '0',
                "El Comprobante {$xmlFileNameWithoutExt}, ha sido aceptado",
                'PK_FAKE_CDR_ZIP_CONTENT'
            );
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'CDR recuperado', 'PK_FAKE_CDR_ZIP_CONTENT');
        }
    };
    app()->instance(SunatGatewayInterface::class, $gatewaySpy);

    // 1. Landing & Register
    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('welcome', false));

    $this->post('/register', [
        'name' => 'Carlos Técnico',
        'email' => 'carlos@techstore.pe',
        'password' => 'Password123!',
        'password_confirmation' => 'Password123!',
    ])->assertRedirect('/dashboard');

    $user = User::where('email', 'carlos@techstore.pe')->firstOrFail();

    // 2. Company Onboarding with real OpenSSL PKCS#12 (.pfx)
    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }
    $privKey = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => '20600888999'], $privKey, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $privKey, 365, $csrOptions);
    openssl_pkcs12_export($x509, $pfxBinary, $privKey, 'clave123');
    $pfxFile = UploadedFile::fake()->createWithContent('cdt.pfx', $pfxBinary);

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20600888999',
            'razon_social' => 'TECH STORE PERU EIRL',
            'nombre_comercial' => 'TechStore Lima',
            'direccion' => 'AV. WILSON 1234 LIMA',
            'ubigeo' => '150101',
            'cta_detraccion' => '00-000-123456',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => 'moddatos',
            'sunat_env' => 'beta',
            'cdt_file' => $pfxFile,
            'cdt_password' => 'clave123',
        ])
        ->assertRedirect('/settings/company');

    $user->refresh();
    $company = $user->company;
    expect($company->series()->count())->toBe(4)
        ->and(Customer::withoutGlobalScopes()->where('company_id', $company->id)->where('doc_number', '00000000')->exists())->toBeTrue();

    // 3. Customer creation + Catalog create/edit/toggle
    $this->actingAs($user)
        ->post('/customers', [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE EMPRESA SAC',
            'address' => 'AV. JAVIER PRADO 500',
            'phone' => '999111222',
        ])
        ->assertRedirect();

    $customer = Customer::where('doc_number', '20100000001')->firstOrFail();

    $this->actingAs($user)
        ->post('/items', [
            'type' => 'service',
            'code' => 'SRV-MANT',
            'name' => 'Mantenimiento Servidor',
            'unit_code' => 'ZZ',
            'price_pen' => 750.00,
            'igv_type' => '10',
            'is_detraction_eligible' => true,
            'detraction_code' => '020',
        ])
        ->assertRedirect();

    $item = Item::where('code', 'SRV-MANT')->firstOrFail();

    $this->actingAs($user)
        ->patch("/items/{$item->id}", [
            'type' => 'service',
            'code' => 'SRV-MANT',
            'name' => 'Mantenimiento Completo PC y Servidor',
            'unit_code' => 'ZZ',
            'price_pen' => 800.00,
            'igv_type' => '10',
            'is_detraction_eligible' => true,
            'detraction_code' => '020',
        ])
        ->assertRedirect();

    $this->actingAs($user)->patch("/items/{$item->id}/toggle")->assertRedirect();
    expect($item->fresh()->is_active)->toBeFalse();
    $this->actingAs($user)->patch("/items/{$item->id}/toggle")->assertRedirect();
    expect($item->fresh()->is_active)->toBeTrue();

    // 4. Service Order -> Prefilled Quotation -> Quotation PDF -> Convert to Invoice
    $this->actingAs($user)
        ->post('/service-orders', [
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'brand_model' => 'Lenovo ThinkPad T14',
            'serial_number' => 'SN-1234',
            'problem_description' => 'No enciende',
            'estimated_total' => 800.00,
        ])
        ->assertRedirect('/service-orders');

    $order = ServiceOrder::firstOrFail();

    $this->actingAs($user)
        ->patch("/service-orders/{$order->id}/status", [
            'status' => 'ready',
            'diagnosis' => 'Cambio de placa madre y mantenimiento',
        ])
        ->assertRedirect();

    $this->actingAs($user)
        ->get("/quotations/create?service_order_id={$order->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Quotations/Create', false)
            ->where('prefillOrder.customer_id', $customer->id)
            ->where('prefillOrder.estimated_total', 800)
        );

    $this->actingAs($user)
        ->post('/quotations', [
            'customer_id' => $customer->id,
            'service_order_id' => $order->id,
            'valid_until' => now()->addDays(7)->toDateString(),
            'notes' => 'Garantía 90 días',
            'items' => [[
                'item_id' => $item->id,
                'unit_code' => 'ZZ',
                'description' => 'Mantenimiento Completo PC y Servidor',
                'quantity' => 1,
                'unit_price' => 800.00,
                'igv_type' => '10',
                'is_detraction_eligible' => true,
                'detraction_code' => '020',
            ]],
        ])
        ->assertRedirect('/quotations');

    $quotation = Quotation::firstOrFail();

    $qPdf = $this->get("/q/{$quotation->public_token}/pdf")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($qPdf->getContent())->toStartWith('%PDF-1.');

    $this->actingAs($user)
        ->get("/quotations/{$quotation->id}/convert")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Invoices/Create', false)
            ->where('prefill.doc_type', '01')
            ->where('prefill.customer_id', $customer->id)
            ->where('prefill.quotation_id', $quotation->id)
        );

    // 5. Issue Factura with Detraction (1001) + real Greenter signed XML + sync SUNAT job
    $this->actingAs($user)
        ->post('/invoices', [
            'doc_type' => '01',
            'customer_id' => $customer->id,
            'quotation_id' => $quotation->id,
            'items' => [[
                'item_id' => $item->id,
                'unit_code' => 'ZZ',
                'description' => 'Mantenimiento Completo PC y Servidor',
                'quantity' => 1,
                'unit_price' => 800.00,
                'igv_type' => '10',
                'is_detraction_eligible' => true,
                'detraction_code' => '020',
            ]],
        ])
        ->assertRedirect();

    $invoice = Invoice::where('doc_type', '01')->firstOrFail();
    expect($invoice->series)->toBe('F001')
        ->and($invoice->number)->toBe(1)
        ->and($invoice->operation_type)->toBe('1001')
        ->and((float) $invoice->detraction_amount)->toBe(96.00)
        ->and($invoice->sunat_status)->toBe('accepted')
        ->and($invoice->cdr_path)->not->toBeNull()
        ->and($quotation->fresh()->status)->toBe('invoiced');

    $signedXml = Storage::disk('local')->get($invoice->xml_path);
    expect($signedXml)->toContain('ds:Signature')
        ->and($signedXml)->toContain('Operación sujeta a detracción');

    // Double-conversion blocked once invoiced
    $this->actingAs($user)
        ->get("/quotations/{$quotation->id}/convert")
        ->assertRedirect('/quotations')
        ->assertSessionHas('error');

    // 6. Public Portal & Downloads (HTML, A4 PDF, Signed XML, CDR ZIP)
    $this->get("/p/{$invoice->public_token}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Public/InvoiceView', false)
            ->where('invoice.sunat_status', 'accepted')
            ->where('cdrReady', true)
        );

    $invPdf = $this->get("/p/{$invoice->public_token}/pdf")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($invPdf->getContent())->toStartWith('%PDF-1.');
    $this->get("/p/{$invoice->public_token}/xml")->assertOk();
    $this->get("/p/{$invoice->public_token}/cdr")->assertOk();

    // 7. Credit Note (07 / FC01) referencing accepted F001-1
    $this->actingAs($user)
        ->post("/invoices/{$invoice->id}/credit-notes", [
            'reason_code' => '01',
            'reason_desc' => 'ANULACION DE LA OPERACION',
        ])
        ->assertRedirect();

    $creditNote = Invoice::where('doc_type', '07')->firstOrFail();
    expect($creditNote->series)->toBe('FC01')
        ->and($creditNote->number)->toBe(1)
        ->and($creditNote->sunat_status)->toBe('accepted')
        ->and($gatewaySpy->sentDocuments)->toBe([
            '20600888999-01-F001-1',
            '20600888999-07-FC01-1',
        ]);

    $ncPdf = $this->get("/p/{$creditNote->public_token}/pdf")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($ncPdf->getContent())->toStartWith('%PDF-1.');
});
