<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Series;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Modules\SunatGateway\Services\GreenterSunatGateway;
use App\Support\CpeStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('cpe storage uses configured s3 disk for cdt, signed xml, cdr zip, and public downloads', function () {
    Storage::fake('s3');
    Storage::fake('local');
    config()->set('filesystems.default', 's3');
    config()->set('filesystems.cpe_disk', 's3');
    config()->set('queue.default', 'sync');

    expect(CpeStorage::diskName())->toBe('s3');

    $realGateway = new GreenterSunatGateway;
    app()->instance(SunatGatewayInterface::class, new class($realGateway) implements SunatGatewayInterface
    {
        public function __construct(private GreenterSunatGateway $realGateway) {}

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return $this->realGateway->buildAndSign($company, $payload);
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado S3', 'PK_S3_CDR_ZIP');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'CDR S3', 'PK_S3_CDR_ZIP');
        }
    });

    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }
    $priv = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => '20600999888'], $priv, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $priv, 365, $csrOptions);
    openssl_pkcs12_export($x509, $pfx, $priv, 's3pass');

    $user = User::factory()->create(['company_id' => null]);

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20600999888',
            'razon_social' => 'CLOUD STORE SAC',
            'direccion' => 'AV. LIMA 500',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => 'moddatos',
            'sunat_env' => 'beta',
            'cdt_file' => UploadedFile::fake()->createWithContent('cdt.pfx', $pfx),
            'cdt_password' => 's3pass',
        ])
        ->assertRedirect('/settings/company');

    $user->refresh();
    $company = $user->company;
    Storage::disk('s3')->assertExists($company->cdt_pem_path);
    Storage::disk('local')->assertMissing($company->cdt_pem_path);

    $customer = Customer::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'doc_type' => '1',
        'doc_number' => '87654321',
        'name' => 'ANA CLOUD',
    ]);

    expect(Series::where('prefix', 'B001')->exists())->toBeTrue();

    $this->actingAs($user)
        ->post('/invoices', [
            'doc_type' => '03',
            'customer_id' => $customer->id,
            'items' => [[
                'unit_code' => 'NIU',
                'description' => 'Mouse USB',
                'quantity' => 1,
                'unit_price' => 59.00,
                'igv_type' => '10',
            ]],
        ])
        ->assertRedirect();

    $invoice = Invoice::firstOrFail();
    expect($invoice->sunat_status)->toBe('accepted');

    Storage::disk('s3')->assertExists($invoice->xml_path);
    Storage::disk('s3')->assertExists($invoice->cdr_path);
    Storage::disk('local')->assertMissing($invoice->xml_path);
    Storage::disk('local')->assertMissing($invoice->cdr_path);

    $this->get("/p/{$invoice->public_token}/xml")->assertOk();
    $this->get("/p/{$invoice->public_token}/cdr")->assertOk();
});

test('health endpoints /up and /up/db respond with 200', function () {
    $this->get('/up')->assertOk();
    $this->getJson('/up/db')->assertOk()->assertJson(['ok' => true]);
});
