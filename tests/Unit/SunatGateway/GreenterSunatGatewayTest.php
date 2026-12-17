<?php

use App\Models\Company;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Modules\SunatGateway\Services\SunatErrorClassifier;
use Greenter\Ws\Services\SoapClient;
use Greenter\Ws\Services\SunatEndpoints;
use Greenter\Ws\Services\WsdlProvider;
use Greenter\XMLSecLibs\Sunat\SignedXml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function generateTestPem(): string
{
    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }

    $priv = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => '20600123456'], $priv, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $priv, 365, $csrOptions);
    openssl_pkey_export($priv, $privPem, null, $sslOptions);
    openssl_x509_export($x509, $certPem);

    return $privPem."\n".$certPem;
}

function makeFakeCdrZip(string $responseCode, string $description, string $xmlFileName = 'R-20600123456-01-F001-15.xml'): string
{
    $cdrXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<ar:ApplicationResponse xmlns:ar="urn:oasis:names:specification:ubl:schema:xsd:ApplicationResponse-2"
    xmlns:cac="urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2"
    xmlns:cbc="urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2">
    <cbc:ID>1</cbc:ID>
    <cac:DocumentResponse>
        <cac:Response>
            <cbc:ReferenceID>F001-15</cbc:ReferenceID>
            <cbc:ResponseCode>{$responseCode}</cbc:ResponseCode>
            <cbc:Description>{$description}</cbc:Description>
        </cac:Response>
    </cac:DocumentResponse>
</ar:ApplicationResponse>
XML;

    $tmpPath = tempnam(sys_get_temp_dir(), 'cdr_');
    $zip = new ZipArchive;
    $zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString($xmlFileName, $cdrXml);
    $zip->close();

    $binary = file_get_contents($tmpPath);
    @unlink($tmpPath);

    return (string) $binary;
}

function makeGatewayWithFakeSoap(callable $callHandler, array &$recorded): GreenterSunatGateway
{
    return new class($callHandler, $recorded) extends GreenterSunatGateway
    {
        /** @var callable */
        private $handler;

        private array $recorded;

        public function __construct(callable $handler, array &$recorded)
        {
            parent::__construct();
            $this->handler = $handler;
            $this->recorded = &$recorded;
        }

        protected function createSoapClient(?string $wsdl = null): SoapClient
        {
            $this->recorded['wsdl'] = $wsdl;

            return new class($wsdl ?? WsdlProvider::getBillPath(), $this->handler, $this->recorded) extends SoapClient
            {
                /** @var callable */
                private $handler;

                private array $recorded;

                public function __construct(string $wsdl, callable $handler, array &$recorded)
                {
                    parent::__construct($wsdl);
                    $this->handler = $handler;
                    $this->recorded = &$recorded;
                }

                public function setService(?string $url): void
                {
                    $this->recorded['service'] = $url;
                }

                public function setCredentials(?string $user, ?string $password): void
                {
                    $this->recorded['user'] = $user;
                    $this->recorded['password'] = $password;
                }

                public function call($function, $arguments)
                {
                    $this->recorded['calls'][] = ['function' => $function, 'arguments' => $arguments];

                    return ($this->handler)($function, $arguments);
                }
            };
        }
    };
}

test('buildAndSign generates signed UBL 2.1 XML with detraction node and QR payload', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'razon_social' => 'TECH STORE SAC',
        'direccion' => 'AV. WILSON 1020',
        'ubigeo' => '150101',
        'cta_detraccion' => '00-000-123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    $pem = generateTestPem();
    Storage::disk('local')->put('tenants/1/cert.pem', $pem);

    $gateway = new GreenterSunatGateway;
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 15,
        'issue_date' => '2026-12-01',
        'operation_type' => '1001',
        'subtotal' => 847.46,
        'igv' => 152.54,
        'total' => 1000.00,
        'detraction' => [
            'code' => '020',
            'percent' => 12.00,
            'amount' => 120.00,
            'account' => '00-000-123456',
        ],
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'ZZ',
                'description' => 'Mantenimiento integral de servidores',
                'quantity' => 1,
                'unit_value' => 847.4576,
                'unit_price' => 1000.00,
                'igv_type' => '10',
                'igv_amount' => 152.54,
                'line_total' => 1000.00,
            ],
        ],
    ]);

    $verifier = new SignedXml;
    $verifier->setCertificate($pem);

    expect($result->xmlContent)->toContain('<ds:Signature')
        ->and($verifier->verifyXml($result->xmlContent))->toBeTrue()
        ->and($result->xmlContent)->toContain('1001')
        ->and($result->xmlContent)->toContain('00-000-123456')
        ->and($result->xmlContent)->toContain('languageLocaleID="1000"')
        ->and($result->xmlContent)->toContain('languageLocaleID="2006"')
        ->and($result->xmlContent)->toContain('Operación sujeta a detracción')
        ->and($result->hashCpe)->not->toBeEmpty()
        ->and($result->qrPayload)->toContain('20600123456|01|F001|15|152.54|1000.00|2026-12-01|6|20100000001|');
});

test('buildAndSign generates signed Credit Note XML referencing parent document', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/1/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway;
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '07',
        'series' => 'FC01',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'operation_type' => '0101',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'related_doc_type' => '01',
        'related_series_number' => 'F001-15',
        'credit_note_reason_code' => '01',
        'credit_note_reason_desc' => 'ANULACION DE LA OPERACION',
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'NIU',
                'description' => 'Teclado mecanico',
                'quantity' => 1,
                'unit_value' => 100.00,
                'unit_price' => 118.00,
                'igv_type' => '10',
                'igv_amount' => 18.00,
                'line_total' => 118.00,
            ],
        ],
    ]);

    expect($result->xmlContent)->toContain('<CreditNote')
        ->and($result->xmlContent)->toContain('F001-15')
        ->and($result->xmlContent)->toContain('ANULACION DE LA OPERACION')
        ->and($result->xmlContent)->not->toContain('languageLocaleID="2006"');
});

test('buildAndSign generates signed Boleta XML with exonerated items and throws when pem is missing', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/1/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway;
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '03',
        'series' => 'B001',
        'number' => 7,
        'issue_date' => '2026-12-01',
        'operation_type' => '0101',
        'subtotal' => 200.00,
        'igv' => 0.00,
        'total' => 200.00,
        'customer' => [
            'doc_type' => '1',
            'doc_number' => '12345678',
            'name' => 'JUAN PEREZ',
        ],
        'items' => [
            [
                'unit_code' => 'NIU',
                'description' => 'Libro tecnico exonerado',
                'quantity' => 2,
                'unit_value' => 100.00,
                'unit_price' => 100.00,
                'igv_type' => '20',
                'igv_amount' => 0.00,
                'line_total' => 200.00,
            ],
        ],
    ]);

    expect($result->xmlContent)->toContain('<Invoice')
        ->and($result->xmlContent)->toContain('>03</cbc:InvoiceTypeCode>')
        ->and($result->xmlContent)->toContain('>9997</cbc:ID>')
        ->and($result->xmlContent)->not->toContain('Detraccion')
        ->and($result->xmlContent)->not->toContain('languageLocaleID="2006"')
        ->and($result->qrPayload)->toContain('20600123456|03|B001|7|0.00|200.00|2026-12-01|1|12345678|');

    $unconfigured = Company::factory()->create(['cdt_pem_path' => null]);
    expect(fn () => $gateway->buildAndSign($unconfigured, []))
        ->toThrow(RuntimeException::class);
});

test('error classifier distinguishes 1033, transient errors, and definitive tax rejections', function () {
    $classifier = new SunatErrorClassifier;

    expect($classifier->classifyErrorCode('1033'))->toBe(SunatSendOutcome::AlreadyExists1033)
        ->and($classifier->classifyErrorCode('0130'))->toBe(SunatSendOutcome::TransientFailure)
        ->and($classifier->classifyErrorCode('HTTP'))->toBe(SunatSendOutcome::TransientFailure)
        ->and($classifier->classifyErrorCode('2000'))->toBe(SunatSendOutcome::Rejected)
        ->and($classifier->classifyErrorCode('2335'))->toBe(SunatSendOutcome::Rejected)
        ->and($classifier->classifyErrorCode('3999'))->toBe(SunatSendOutcome::Rejected)
        ->and($classifier->formatFriendlyMessage('1033', 'raw'))->toContain('CDR')
        ->and($classifier->formatFriendlyMessage('2017', 'raw'))->toContain('RUC')
        ->and($classifier->formatFriendlyMessage('2324', 'raw'))->toContain('anulado')
        ->and($classifier->formatFriendlyMessage('2335', 'Error XML'))->toBe('[2335] Error XML');
});

test('sendSignedXml sends zipped XML to configured endpoint and maps CDR and SOAP fault outcomes', function () {
    $companyBeta = Company::factory()->create([
        'ruc' => '20600123456',
        'sunat_sol_user' => 'MODDATOS',
        'sunat_sol_pass_enc' => 'moddatos',
        'sunat_env' => 'beta',
    ]);

    // Accepted CDR (code 0)
    $recorded = [];
    $acceptedZip = makeFakeCdrZip('0', 'La Factura numero F001-15, ha sido aceptada');
    $gateway = makeGatewayWithFakeSoap(function ($function, $arguments) use ($acceptedZip) {
        expect($function)->toBe('sendBill')
            ->and($arguments['parameters']['fileName'])->toBe('20600123456-01-F001-15.zip');

        return (object) ['applicationResponse' => $acceptedZip];
    }, $recorded);

    $res = $gateway->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($recorded['service'])->toBe(SunatEndpoints::FE_BETA)
        ->and($recorded['user'])->toBe('20600123456MODDATOS')
        ->and($recorded['password'])->toBe('moddatos')
        ->and($res->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($res->code)->toBe('0')
        ->and($res->message)->toBe('La Factura numero F001-15, ha sido aceptada')
        ->and($res->cdrZip)->toBe($acceptedZip);

    // AcceptedWithObs CDR (code 4001) on prod endpoint
    $companyProd = Company::factory()->create([
        'ruc' => '20600999888',
        'sunat_sol_user' => 'FACTURAD',
        'sunat_sol_pass_enc' => 'claveProd',
        'sunat_env' => 'prod',
    ]);
    $recordedObs = [];
    $obsZip = makeFakeCdrZip('4001', 'Aceptado con observaciones', 'R-20600999888-01-F001-16.xml');
    $gatewayObs = makeGatewayWithFakeSoap(fn () => (object) ['applicationResponse' => $obsZip], $recordedObs);
    $resObs = $gatewayObs->sendSignedXml($companyProd, '20600999888-01-F001-16', '<Invoice/>');
    expect($recordedObs['service'])->toBe(SunatEndpoints::FE_PRODUCCION)
        ->and($recordedObs['user'])->toBe('20600999888FACTURAD')
        ->and($resObs->outcome)->toBe(SunatSendOutcome::AcceptedWithObs)
        ->and($resObs->code)->toBe('4001');

    // SoapFault 1033 -> AlreadyExists1033
    $recorded1033 = [];
    $gateway1033 = makeGatewayWithFakeSoap(function () {
        throw new SoapFault('soap-env:Client.1033', 'El comprobante ya fue informado');
    }, $recorded1033);
    $res1033 = $gateway1033->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($res1033->outcome)->toBe(SunatSendOutcome::AlreadyExists1033)
        ->and($res1033->code)->toBe('1033');

    // SoapFault 2335 -> Rejected
    $recorded2335 = [];
    $gateway2335 = makeGatewayWithFakeSoap(function () {
        throw new SoapFault('soap-env:Client.2335', 'Documento rechazado');
    }, $recorded2335);
    $res2335 = $gateway2335->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($res2335->outcome)->toBe(SunatSendOutcome::Rejected)
        ->and($res2335->code)->toBe('2335');

    // Empty applicationResponse -> TransientFailure CDR
    $recordedNoCdr = [];
    $gatewayNoCdr = makeGatewayWithFakeSoap(fn () => (object) ['applicationResponse' => null], $recordedNoCdr);
    $resNoCdr = $gatewayNoCdr->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($resNoCdr->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($resNoCdr->code)->toBe('CDR');

    // SoapFault with empty faultstring falls back to default connection error message
    $recordedEmptyFault = [];
    $gatewayEmptyFault = makeGatewayWithFakeSoap(function () {
        throw new SoapFault('soap-env:Server.0130', '');
    }, $recordedEmptyFault);
    $resEmptyFault = $gatewayEmptyFault->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($resEmptyFault->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($resEmptyFault->code)->toBe('0130')
        ->and($resEmptyFault->message)->toBe('[0130] Error de conexión con SUNAT');

    // Unexpected transport exception -> TransientFailure HTTP
    $recordedErr = [];
    $gatewayErr = makeGatewayWithFakeSoap(function () {
        throw new RuntimeException('Socket timeout');
    }, $recordedErr);
    $resErr = $gatewayErr->sendSignedXml($companyBeta, '20600123456-01-F001-15', '<Invoice/>');
    expect($resErr->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($resErr->code)->toBe('HTTP')
        ->and($resErr->message)->toContain('Socket timeout');
});

test('consultCdr guards beta environment and retrieves production CDR or handles missing content', function () {
    $companyBeta = Company::factory()->create(['sunat_env' => 'beta']);
    $gateway = new GreenterSunatGateway;

    $betaRes = $gateway->consultCdr($companyBeta, '01', 'F001', 15);
    expect($betaRes->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($betaRes->code)->toBe('BETA');

    $companyProd = Company::factory()->create([
        'ruc' => '20600123456',
        'sunat_sol_user' => 'FACTURAD',
        'sunat_sol_pass_enc' => 'claveProd',
        'sunat_env' => 'prod',
    ]);

    // Prod CDR found
    $recorded = [];
    $cdrZip = makeFakeCdrZip('0', 'La Factura numero F001-15, ha sido aceptada');
    $gatewayProd = makeGatewayWithFakeSoap(function ($function, $arguments) use ($cdrZip) {
        expect($function)->toBe('getStatusCdr')
            ->and($arguments['parameters'])->toBe([
                'rucComprobante' => '20600123456',
                'tipoComprobante' => '01',
                'serieComprobante' => 'F001',
                'numeroComprobante' => 15,
            ]);

        return (object) [
            'statusCdr' => (object) [
                'statusCode' => '0004',
                'statusMessage' => 'La constancia existe',
                'content' => $cdrZip,
            ],
        ];
    }, $recorded);

    $prodRes = $gatewayProd->consultCdr($companyProd, '01', 'F001', 15);
    expect($recorded['wsdl'])->toBe(WsdlProvider::getConsultPath())
        ->and($recorded['service'])->toBe(SunatEndpoints::FE_CONSULTA_CDR)
        ->and($prodRes->outcome)->toBe(SunatSendOutcome::Accepted)
        ->and($prodRes->code)->toBe('0')
        ->and($prodRes->cdrZip)->toBe($cdrZip);

    // Prod status without CDR content (e.g. statusCode 0001 / no content)
    $recordedEmpty = [];
    $gatewayEmpty = makeGatewayWithFakeSoap(fn () => (object) [
        'statusCdr' => (object) [
            'statusCode' => '0001',
            'statusMessage' => 'El comprobante existe pero no tiene CDR disponible',
        ],
    ], $recordedEmpty);

    $emptyRes = $gatewayEmpty->consultCdr($companyProd, '01', 'F001', 15);
    expect($emptyRes->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($emptyRes->code)->toBe('0001')
        ->and($emptyRes->message)->toContain('no tiene CDR disponible');

    // Prod SoapFault during consultCdr -> TransientFailure
    $recordedFault = [];
    $gatewayFault = makeGatewayWithFakeSoap(function () {
        throw new SoapFault('soap-env:Server.0130', 'Sistema ocupado');
    }, $recordedFault);
    $faultRes = $gatewayFault->consultCdr($companyProd, '01', 'F001', 15);
    expect($faultRes->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($faultRes->code)->toBe('0130');

    // Prod 100..1999 exception statusCode without CDR content preserves statusMessage instead of empty string
    $recordedNotFound = [];
    $gatewayNotFound = makeGatewayWithFakeSoap(fn () => (object) [
        'statusCdr' => (object) [
            'statusCode' => '0127',
            'statusMessage' => 'El ticket no existe',
        ],
    ], $recordedNotFound);
    $notFoundRes = $gatewayNotFound->consultCdr($companyProd, '01', 'F001', 15);
    expect($notFoundRes->outcome)->toBe(SunatSendOutcome::TransientFailure)
        ->and($notFoundRes->code)->toBe('0127')
        ->and($notFoundRes->message)->toBe('El ticket no existe');
});

test('createSoapClient enables TLS server certificate verification and optional CA bundle', function () {
    $gateway = new class extends GreenterSunatGateway
    {
        public function exposeSoapClient(?string $wsdl = null): SoapClient
        {
            return $this->createSoapClient($wsdl);
        }
    };

    $client = $gateway->exposeSoapClient();
    $context = ((array) $client)["\0SoapClient\0_stream_context"];
    $sslOptions = stream_context_get_options($context)['ssl'] ?? [];

    expect($sslOptions['verify_peer'] ?? null)->toBeTrue()
        ->and($sslOptions['verify_peer_name'] ?? null)->toBeTrue()
        ->and($sslOptions['allow_self_signed'] ?? null)->toBeFalse()
        ->and($sslOptions)->not->toHaveKey('cafile');

    config()->set('services.sunat.ca_bundle', '/etc/ssl/certs/sunat-ca.pem');
    $clientWithCa = $gateway->exposeSoapClient(WsdlProvider::getConsultPath());
    $contextWithCa = ((array) $clientWithCa)["\0SoapClient\0_stream_context"];
    $sslOptionsWithCa = stream_context_get_options($contextWithCa)['ssl'] ?? [];

    expect($sslOptionsWithCa['verify_peer'] ?? null)->toBeTrue()
        ->and($sslOptionsWithCa['cafile'] ?? null)->toBe('/etc/ssl/certs/sunat-ca.pem');
});

test('buildAndSign attaches legend 2006 for 1001 operation without detraction block and omits it for standard 0101 invoice', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'cdt_pem_path' => 'tenants/1/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/1/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway;
    $basePayload = [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 20,
        'issue_date' => '2026-12-01',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'NIU',
                'description' => 'Producto estándar',
                'quantity' => 1,
                'unit_value' => 100.00,
                'unit_price' => 118.00,
                'igv_type' => '10',
                'igv_amount' => 18.00,
                'line_total' => 118.00,
            ],
        ],
    ];

    $regular = $gateway->buildAndSign($company, array_merge($basePayload, ['operation_type' => '0101']));
    $detractionOp = $gateway->buildAndSign($company, array_merge($basePayload, ['operation_type' => '1001', 'number' => 21]));

    expect($regular->xmlContent)->not->toContain('languageLocaleID="2006"')
        ->and($detractionOp->xmlContent)->toContain('languageLocaleID="2006"')
        ->and($detractionOp->xmlContent)->toContain('Operación sujeta a detracción');
});

test('app container resolves SunatGatewayInterface to GreenterSunatGateway', function () {
    expect(app(SunatGatewayInterface::class))->toBeInstanceOf(GreenterSunatGateway::class);
});

test('buildAndSign emits company departamento, provincia, and distrito from ubigeo 050101 in XML Address', function () {
    Storage::fake('local');
    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'direccion' => 'JR. 28 DE JULIO 450',
        'ubigeo' => '050101',
        'departamento' => 'AYACUCHO',
        'provincia' => 'HUAMANGA',
        'distrito' => 'AYACUCHO',
        'cdt_pem_path' => 'tenants/aya/cert.pem',
    ]);
    Storage::disk('local')->put('tenants/aya/cert.pem', generateTestPem());

    $gateway = new GreenterSunatGateway;
    $result = $gateway->buildAndSign($company, [
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-14',
        'operation_type' => '0101',
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'customer' => [
            'doc_type' => '6',
            'doc_number' => '20100000001',
            'name' => 'CLIENTE CORP SAC',
        ],
        'items' => [
            [
                'unit_code' => 'NIU',
                'description' => 'Servicio técnico',
                'quantity' => 1,
                'unit_value' => 100.00,
                'unit_price' => 118.00,
                'igv_type' => '10',
                'igv_amount' => 18.00,
                'line_total' => 118.00,
            ],
        ],
    ]);

    expect($result->xmlContent)
        ->toContain('050101')
        ->toContain('<cbc:CountrySubentity>AYACUCHO</cbc:CountrySubentity>')
        ->toContain('<cbc:CityName>HUAMANGA</cbc:CityName>')
        ->toContain('<cbc:District>AYACUCHO</cbc:District>');
});
