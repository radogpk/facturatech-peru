<?php

use App\Models\Company;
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
