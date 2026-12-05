<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Series;
use App\Models\User;
use App\Modules\BillingCore\Services\SalesReport;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Support\ExchangeRate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    $this->gateway = new class implements SunatGatewayInterface
    {
        public ?array $lastPayload = null;

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            $this->lastPayload = $payload;

            return new SunatBuildResult('<Invoice>signed</Invoice>', 'HASH', "{$company->ruc}|{$payload['series']}|{$payload['number']}");
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
    };
    app()->instance(SunatGatewayInterface::class, $this->gateway);

    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc', 'cta_detraccion' => '00-000-123456', 'sunat_env' => 'prod']);
    $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    foreach ([['01', 'F001'], ['03', 'B001'], ['07', 'FC01']] as [$docType, $prefix]) {
        Series::create(['company_id' => $this->company->id, 'doc_type' => $docType, 'prefix' => $prefix, 'current_number' => 0]);
    }
    $this->business = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '6', 'doc_number' => '20100066603', 'name' => 'MINERA ANDINA SAC']);
});

/** A printer sale (no detraction) or a repair service (detraction 020), at the given unit price. */
function printerFactura(object $test, array $extra = [], float $price = 1000, bool $service = false)
{
    return $test->actingAs($test->user)->post('/invoices', [
        'doc_type' => '01',
        'customer_id' => $test->business->id,
        'items' => [[
            'unit_code' => $service ? 'ZZ' : 'NIU',
            'description' => $service ? 'Mantenimiento de impresora industrial' : 'Impresora industrial Zebra ZT411',
            'quantity' => 1,
            'unit_price' => $price,
            'igv_type' => '10',
            'is_detraction_eligible' => $service,
            'detraction_code' => $service ? '020' : null,
        ]],
        ...$extra,
    ]);
}

test('a credit sale stores its installments and sends them to SUNAT', function () {
    $this->travelTo(now()->setDate(2026, 12, 4)->setTime(10, 0));

    printerFactura($this, [
        'payment_method' => 'credito',
        'installments' => [
            ['amount' => 500, 'due_date' => '2027-02-02'],
            ['amount' => 500, 'due_date' => '2027-01-03'],
        ],
    ])->assertSessionHasNoErrors();

    $invoice = Invoice::sole();
    expect($invoice->payment_method)->toBe('credito')
        ->and($invoice->installments)->toEqual([
            ['number' => 1, 'amount' => 500.0, 'due_date' => '2027-01-03'],
            ['number' => 2, 'amount' => 500.0, 'due_date' => '2027-02-02'],
        ])
        ->and($this->gateway->lastPayload['payment'])->toEqual([
            'net_amount' => 1000.0,
            'installments' => $invoice->installments,
        ]);
});

test('installments must add up to the total minus the detraction', function () {
    // S/ 1,180 repair: the customer deposits 12% (141.60) to the Banco de la Nación and owes 1,038.40.
    printerFactura($this, [
        'payment_method' => 'credito',
        'installments' => [['amount' => 1180, 'due_date' => now()->addDays(30)->toDateString()]],
    ], price: 1180, service: true)->assertSessionHasErrors(['installments' => 'Las cuotas suman 1,180.00, pero deben sumar 1,038.40: el total menos la detracción del 12%.']);

    printerFactura($this, [
        'payment_method' => 'credito',
        'installments' => [['amount' => 1038.40, 'due_date' => now()->addDays(30)->toDateString()]],
    ], price: 1180, service: true)->assertSessionHasNoErrors();

    expect(Invoice::sole())->operation_type->toBe('1001')->detraction_amount->toBe(141.6);
});

test('credit terms are checked: facturas only, at least one future installment', function () {
    $this->actingAs($this->user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '1', 'doc_number' => '45678912'])->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Cabezal', 'quantity' => 1, 'unit_price' => 100, 'igv_type' => '10']],
        'payment_method' => 'credito',
        'installments' => [['amount' => 100, 'due_date' => now()->addDays(30)->toDateString()]],
    ])->assertSessionHasErrors(['payment_method' => 'Las ventas al crédito se emiten con Factura.']);

    printerFactura($this, ['payment_method' => 'credito'])->assertSessionHasErrors('installments');

    printerFactura($this, [
        'payment_method' => 'credito',
        'installments' => [['amount' => 1000, 'due_date' => now()->toDateString()]],
    ])->assertSessionHasErrors(['installments' => 'La cuota 1 debe vencer después de hoy.']);

    expect(Invoice::count())->toBe(0);
});

test('a factura in dollars converts the detraction and its threshold to soles', function () {
    // US$ 300 of service at 3.500 = S/ 1,050: above S/ 700, so the 12% detraction (S/ 126.00) applies.
    printerFactura($this, ['currency' => 'USD', 'exchange_rate' => 3.5], price: 300, service: true)->assertSessionHasNoErrors();

    $invoice = Invoice::sole();
    expect($invoice)
        ->currency->toBe('USD')
        ->exchange_rate->toBe(3.5)
        ->total->toBe(300.0)
        ->operation_type->toBe('1001')
        ->detraction_amount->toBe(126.0)
        ->and($invoice->money($invoice->total))->toBe('US$ 300.00')
        ->and($this->gateway->lastPayload['currency'])->toBe('USD');

    // US$ 150 = S/ 525: below the threshold, no detraction.
    printerFactura($this, ['currency' => 'USD', 'exchange_rate' => 3.5], price: 150, service: true)->assertSessionHasNoErrors();
    expect(Invoice::latest('id')->first()->operation_type)->toBe('0101');
});

test('dollars need an exchange rate', function () {
    printerFactura($this, ['currency' => 'USD'])->assertSessionHasErrors('exchange_rate');
    printerFactura($this, ['currency' => 'EUR', 'exchange_rate' => 4])->assertSessionHasErrors('currency');
});

test('a credit note keeps the currency of the original, and reports add everything up in soles', function () {
    printerFactura($this, ['currency' => 'USD', 'exchange_rate' => 3.5], price: 200)->assertSessionHasNoErrors();
    printerFactura($this, price: 118)->assertSessionHasNoErrors();
    Invoice::query()->update(['sunat_status' => 'accepted']);
    $usd = Invoice::where('currency', 'USD')->sole();

    $this->actingAs($this->user)->post("/invoices/{$usd->id}/credit-notes", ['reason_code' => '01', 'reason_desc' => 'ANULACION'])->assertSessionHasNoErrors();
    $note = Invoice::where('doc_type', '07')->sole();
    expect($note)->currency->toBe('USD')->exchange_rate->toBe(3.5)->total->toBe(200.0)->payment_method->toBe('contado');

    Invoice::query()->update(['sunat_status' => 'accepted']);
    $summary = SalesReport::forMonth($this->company->fresh(), now()->format('Y-m'))->summary();
    expect($summary['facturas']['total'])->toBe(818.0)  // 200 × 3.5 + 118
        ->and($summary['credit_notes']['total'])->toBe(700.0)
        ->and($summary['net']['total'])->toBe(118.0);
});

test('the signed XML carries the credit terms and the currency SUNAT expects', function () {
    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
    }
    $key = openssl_pkey_new($sslOptions);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => '20000000001'], $key, $sslOptions), null, $key, 30, $sslOptions);
    openssl_pkey_export($key, $keyPem, null, $sslOptions);
    openssl_x509_export($cert, $certPem);
    Storage::disk('local')->put('tenants/xml/cert.pem', $keyPem."\n".$certPem);
    $company = Company::factory()->make(['ruc' => '20000000001', 'cdt_pem_path' => 'tenants/xml/cert.pem']);

    $xml = (new GreenterSunatGateway)->buildAndSign($company, [
        'doc_type' => '01', 'series' => 'F001', 'number' => 7, 'issue_date' => '2026-12-04', 'operation_type' => '1001',
        'currency' => 'USD', 'subtotal' => 254.24, 'igv' => 45.76, 'total' => 300.00,
        'detraction' => ['code' => '020', 'percent' => 12.0, 'amount' => 126.00, 'account' => '00-000-123456'],
        'payment' => ['net_amount' => 264.00, 'installments' => [
            ['number' => 1, 'amount' => 132.00, 'due_date' => '2027-01-03'],
            ['number' => 2, 'amount' => 132.00, 'due_date' => '2027-02-02'],
        ]],
        'customer' => ['doc_type' => '6', 'doc_number' => '20100066603', 'name' => 'MINERA ANDINA SAC'],
        'items' => [['unit_code' => 'ZZ', 'description' => 'Mantenimiento', 'quantity' => 1, 'unit_value' => 254.2373, 'unit_price' => 300.00, 'igv_type' => '10', 'igv_amount' => 45.76, 'line_total' => 300.00]],
    ])->xmlContent;

    expect($xml)
        ->toContain('<cbc:DocumentCurrencyCode>USD</cbc:DocumentCurrencyCode>')
        ->toContain('<cbc:PaymentMeansID>Credito</cbc:PaymentMeansID>')
        ->toContain('<cbc:Amount currencyID="USD">264.00</cbc:Amount>')
        ->toContain('<cbc:PaymentMeansID>Cuota002</cbc:PaymentMeansID>')
        ->toContain('<cbc:PaymentDueDate>2027-02-02</cbc:PaymentDueDate>')
        ->toContain('<cbc:Amount currencyID="PEN">126.00</cbc:Amount>');  // the detraction stays in soles
});

test('the invoice form gets the SUNAT exchange rate of the day', function () {
    Http::fake([ExchangeRate::SOURCE_URL => Http::response("04/12/2026|3.473|3.477|\n")]);

    $this->actingAs($this->user)->get('/invoices/create')
        ->assertInertia(fn (Assert $page) => $page->component('Invoices/Create')->missing('exchangeRate')
            ->loadDeferredProps(fn (Assert $reload) => $reload->where('exchangeRate', ['date' => '2026-12-04', 'buy' => 3.473, 'sell' => 3.477])));

    expect(ExchangeRate::parse('<html>error</html>'))->toBeNull();
});
