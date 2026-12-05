<?php

use App\Models\Company;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\TaxCalculator;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use Illuminate\Support\Facades\Storage;

function makeBetaCompanyForSmokeTest(): Company
{
    Storage::fake('local');

    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }

    $priv = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => '20000000001'], $priv, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $priv, 30, $csrOptions);
    openssl_pkey_export($priv, $privPem, null, $sslOptions);
    openssl_x509_export($x509, $certPem);
    Storage::disk('local')->put('tenants/beta/cert.pem', $privPem."\n".$certPem);

    return Company::factory()->make([
        'ruc' => '20000000001',
        'razon_social' => 'EMPRESA BETA SAC',
        'sunat_sol_user' => 'MODDATOS',
        'sunat_sol_pass_enc' => 'moddatos',
        'sunat_env' => 'beta',
        'cdt_pem_path' => 'tenants/beta/cert.pem',
    ]);
}

/** @group sunat-beta */
test('sends real invoice XML to SUNAT FE_BETA and receives CDR code 0', function () {
    $company = makeBetaCompanyForSmokeTest();
    $gateway = new GreenterSunatGateway;

    $built = $gateway->buildAndSign($company, [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'operation_type' => '0101',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE BETA SAC',
        ],
        'items' => [[
            'unit_code' => 'NIU',
            'description' => 'Item Beta',
            'quantity' => 1,
            'unit_value' => 100.00,
            'unit_price' => 118.00,
            'igv_type' => '10',
            'igv_amount' => 18.00,
            'line_total' => 118.00,
        ]],
    ]);

    $sent = $gateway->sendSignedXml($company, '20000000001-01-F001-1', $built->xmlContent);
    expect($sent->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($sent->code)->toBe('0');
})->group('sunat-beta');

/** @group sunat-beta */
test('sends real factura with detraction 1001, boleta 03, and credit note 07 to SUNAT FE_BETA', function () {
    $company = makeBetaCompanyForSmokeTest();
    $gateway = new GreenterSunatGateway;

    // 1. Factura con detracción 12% Cód. 020 (> S/ 700, operación 1001)
    $detractionBuilt = $gateway->buildAndSign($company, [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 2,
        'issue_date' => now()->toDateString(),
        'operation_type' => '1001',
        'subtotal' => 677.97,
        'igv' => 122.03,
        'total' => 800.00,
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE BETA SAC',
        ],
        'detraction' => [
            'code' => '020',
            'account' => '00-000-123456',
            'percent' => 12.00,
            'amount' => 96.00,
        ],
        'items' => [[
            'unit_code' => 'ZZ',
            'description' => 'Servicio de mantenimiento de servidor',
            'quantity' => 1,
            'unit_value' => 677.9661,
            'unit_price' => 800.00,
            'igv_type' => '10',
            'igv_amount' => 122.03,
            'line_total' => 800.00,
        ]],
    ]);

    $detractionSent = $gateway->sendSignedXml($company, '20000000001-01-F001-2', $detractionBuilt->xmlContent);
    expect($detractionSent->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($detractionSent->code)->toBe('0');

    // 2. Boleta de Venta 03
    $boletaBuilt = $gateway->buildAndSign($company, [
        'doc_type' => '03',
        'series' => 'B001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'operation_type' => '0101',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'customer' => [
            'doc_type' => '1',
            'doc_number' => '12345678',
            'name' => 'JUAN PEREZ',
        ],
        'items' => [[
            'unit_code' => 'NIU',
            'description' => 'Mouse Gamer RGB',
            'quantity' => 1,
            'unit_value' => 100.00,
            'unit_price' => 118.00,
            'igv_type' => '10',
            'igv_amount' => 18.00,
            'line_total' => 118.00,
        ]],
    ]);

    $boletaSent = $gateway->sendSignedXml($company, '20000000001-03-B001-1', $boletaBuilt->xmlContent);
    expect($boletaSent->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($boletaSent->code)->toBe('0');

    // 3. Nota de Crédito 07 (FC01-1 que anula F001-1)
    $creditNoteBuilt = $gateway->buildAndSign($company, [
        'doc_type' => '07',
        'series' => 'FC01',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'related_doc_type' => '01',
        'related_series_number' => 'F001-1',
        'credit_note_reason_code' => '01',
        'credit_note_reason_desc' => 'ANULACION DE LA OPERACION',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE BETA SAC',
        ],
        'items' => [[
            'unit_code' => 'NIU',
            'description' => 'Item Beta',
            'quantity' => 1,
            'unit_value' => 100.00,
            'unit_price' => 118.00,
            'igv_type' => '10',
            'igv_amount' => 18.00,
            'line_total' => 118.00,
        ]],
    ]);

    $creditNoteSent = $gateway->sendSignedXml($company, '20000000001-07-FC01-1', $creditNoteBuilt->xmlContent);
    expect($creditNoteSent->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($creditNoteSent->code)->toBe('0');
})->group('sunat-beta');

/** @group sunat-beta */
test('sends a multi-line delivery boleta and a partial "devolución por ítem" credit note to SUNAT FE_BETA', function () {
    $company = makeBetaCompanyForSmokeTest();
    $gateway = new GreenterSunatGateway;
    $calculator = new TaxCalculator;
    $customer = ['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES'];

    $boletaCalc = $calculator->calculate('03', [
        new InvoiceLineDto(null, 'NIU', 'Pollo a la brasa 1/4', 3, 18.50, '10'),
        new InvoiceLineDto(null, 'ZZ', 'Costo de envio', 1, 5.00, '10'),
    ], null);

    $boleta = $gateway->buildAndSign($company, [
        'doc_type' => '03', 'series' => 'B001', 'number' => 2, 'issue_date' => now()->toDateString(), 'operation_type' => '0101',
        'subtotal' => $boletaCalc->subtotal, 'igv' => $boletaCalc->igv, 'total' => $boletaCalc->total,
        'customer' => $customer, 'items' => $boletaCalc->computedLines,
    ]);
    $boletaSent = $gateway->sendSignedXml($company, '20000000001-03-B001-2', $boleta->xmlContent);
    expect($boletaSent->outcome)->toBe(SunatSendOutcome::Accepted, "SUNAT: [{$boletaSent->code}] {$boletaSent->message}");

    // The customer returns one of the three chickens.
    $noteCalc = $calculator->calculate('07', [new InvoiceLineDto(null, 'NIU', 'Pollo a la brasa 1/4', 1, 18.50, '10')], null);
    $note = $gateway->buildAndSign($company, [
        'doc_type' => '07', 'series' => 'BC01', 'number' => 1, 'issue_date' => now()->toDateString(),
        'related_doc_type' => '03', 'related_series_number' => 'B001-2',
        'credit_note_reason_code' => '07', 'credit_note_reason_desc' => 'DEVOLUCION POR ITEM',
        'subtotal' => $noteCalc->subtotal, 'igv' => $noteCalc->igv, 'total' => $noteCalc->total,
        'customer' => $customer, 'items' => $noteCalc->computedLines,
    ]);
    $noteSent = $gateway->sendSignedXml($company, '20000000001-07-BC01-1', $note->xmlContent);

    expect($noteSent->outcome)->toBe(SunatSendOutcome::Accepted, "SUNAT: [{$noteSent->code}] {$noteSent->message}")
        ->and($noteCalc->total)->toBe(18.5);
})->group('sunat-beta');

/** @group sunat-beta */
test('SUNAT FE_BETA accepts credit facturas in soles and in dollars with detraction', function () {
    $company = makeBetaCompanyForSmokeTest();
    $gateway = new GreenterSunatGateway;
    $customer = ['doc_type' => '6', 'doc_number' => '20100066603', 'name' => 'CLIENTE BETA SAC'];
    $due = fn (int $days) => now()->addDays($days)->toDateString();

    // Printer sold in soles, two installments.
    $soles = $gateway->buildAndSign($company, [
        'doc_type' => '01', 'series' => 'F001', 'number' => 901, 'issue_date' => now()->toDateString(), 'operation_type' => '0101',
        'currency' => 'PEN', 'subtotal' => 1000.00, 'igv' => 180.00, 'total' => 1180.00,
        'payment' => ['net_amount' => 1180.00, 'installments' => [
            ['number' => 1, 'amount' => 590.00, 'due_date' => $due(30)],
            ['number' => 2, 'amount' => 590.00, 'due_date' => $due(60)],
        ]],
        'customer' => $customer,
        'items' => [['unit_code' => 'NIU', 'description' => 'Impresora industrial', 'quantity' => 1, 'unit_value' => 1000.00, 'unit_price' => 1180.00, 'igv_type' => '10', 'igv_amount' => 180.00, 'line_total' => 1180.00]],
    ]);
    $sent = $gateway->sendSignedXml($company, '20000000001-01-F001-901', $soles->xmlContent);
    expect($sent->outcome)->toBe(SunatSendOutcome::Accepted, "{$sent->code}: {$sent->message}");

    // Repair service in dollars: US$ 300 at 3.5 = S/ 1,050, detraction S/ 126 in soles, US$ 264 owed.
    $dollars = $gateway->buildAndSign($company, [
        'doc_type' => '01', 'series' => 'F001', 'number' => 902, 'issue_date' => now()->toDateString(), 'operation_type' => '1001',
        'currency' => 'USD', 'subtotal' => 254.24, 'igv' => 45.76, 'total' => 300.00,
        'detraction' => ['code' => '020', 'percent' => 12.0, 'amount' => 126.00, 'account' => '00-000-123456'],
        'payment' => ['net_amount' => 264.00, 'installments' => [['number' => 1, 'amount' => 264.00, 'due_date' => $due(30)]]],
        'customer' => $customer,
        'items' => [['unit_code' => 'ZZ', 'description' => 'Mantenimiento de impresora', 'quantity' => 1, 'unit_value' => 254.2373, 'unit_price' => 300.00, 'igv_type' => '10', 'igv_amount' => 45.76, 'line_total' => 300.00]],
    ]);
    $sent = $gateway->sendSignedXml($company, '20000000001-01-F001-902', $dollars->xmlContent);
    expect($sent->outcome)->toBe(SunatSendOutcome::Accepted, "{$sent->code}: {$sent->message}");
})->group('sunat-beta');
