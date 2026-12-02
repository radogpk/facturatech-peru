<?php

use App\Models\Company;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use Illuminate\Support\Facades\Storage;

/** @group sunat-beta */
test('sends real invoice XML to SUNAT FE_BETA and receives CDR code 0', function () {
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

    $company = Company::factory()->make([
        'ruc' => '20000000001',
        'razon_social' => 'EMPRESA BETA SAC',
        'sunat_sol_user' => 'MODDATOS',
        'sunat_sol_pass_enc' => 'moddatos',
        'sunat_env' => 'beta',
        'cdt_pem_path' => 'tenants/beta/cert.pem',
    ]);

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
