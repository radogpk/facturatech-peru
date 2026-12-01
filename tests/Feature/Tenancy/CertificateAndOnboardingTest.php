<?php

use App\Models\Company;
use App\Models\User;
use App\Modules\Tenancy\Services\CertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeTestPkcs12(string $password): string
{
    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (!getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }

    $privkey = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => '20111111111'], $privkey, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $privkey, 365, $csrOptions);
    openssl_pkcs12_export($x509, $pfxOut, $privkey, $password);

    return $pfxOut;
}

test('installFromPkcs12 converts pfx to private pem and records expiry', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);
    $pfx = makeTestPkcs12('secret123');

    $expiresAt = $service->installFromPkcs12($company, $pfx, 'secret123');
    $company->refresh();

    expect($company->cdt_pem_path)->toBe("tenants/{$company->id}/cert.pem")
        ->and($expiresAt->isFuture())->toBeTrue();

    $pem = Storage::disk('local')->get($company->cdt_pem_path);
    expect($pem)->toContain('BEGIN PRIVATE KEY')
        ->and($pem)->toContain('BEGIN CERTIFICATE');
});

test('installFromPkcs12 rejects wrong password with validation exception', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);
    $pfx = makeTestPkcs12('secret123');

    expect(fn () => $service->installFromPkcs12($company, $pfx, 'wrong-pass'))
        ->toThrow(ValidationException::class);
});

test('installFromPem rejects invalid pem content with validation exception', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);

    expect(fn () => $service->installFromPem($company, 'not-a-valid-pem'))
        ->toThrow(ValidationException::class);
});

test('seedDefaultSeries creates F001 B001 FC01 BC01 idempotently', function () {
    $company = Company::factory()->create();
    $service = app(CertificateService::class);

    $service->seedDefaultSeries($company);
    $service->seedDefaultSeries($company);

    expect($company->series()->pluck('prefix')->sort()->values()->all())
        ->toBe(['B001', 'BC01', 'F001', 'FC01']);
});

test('admin can update company settings and upload pfx via controller', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $pfxFile = UploadedFile::fake()->createWithContent('cdt.pfx', makeTestPkcs12('clave123'));

    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => '20600123456',
            'razon_social' => 'TECH STORE SAC',
            'direccion' => 'AV. WILSON 1020 LIMA',
            'ubigeo' => '150101',
            'cta_detraccion' => '00-000-123456',
            'sunat_sol_user' => 'FACTURAD',
            'sunat_sol_pass' => 'SolPass123',
            'sunat_env' => 'beta',
            'cdt_file' => $pfxFile,
            'cdt_password' => 'clave123',
        ])
        ->assertRedirect('/settings/company');

    $company->refresh();
    expect($company->ruc)->toBe('20600123456')
        ->and($company->cdt_pem_path)->not->toBeNull()
        ->and($company->series()->count())->toBe(4);
});

test('non-admin cannot update company settings', function () {
    $company = Company::factory()->create();
    $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

    $this->actingAs($cashier)
        ->post('/settings/company', [
            'ruc' => '20600123456',
            'razon_social' => 'TECH STORE SAC',
            'direccion' => 'AV. WILSON 1020 LIMA',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'FACTURAD',
            'sunat_env' => 'beta',
        ])
        ->assertForbidden();
});

test('company.configured middleware redirects unconfigured company and allows configured company', function () {
    Route::middleware(['auth', 'company.configured'])
        ->get('/_test/company-configured-check', fn () => response('ok'));

    $unconfigured = Company::factory()->create([
        'cdt_pem_path' => null,
        'sunat_sol_user' => null,
    ]);
    $user1 = User::factory()->create(['company_id' => $unconfigured->id, 'role' => 'admin']);

    $this->actingAs($user1)
        ->get('/_test/company-configured-check')
        ->assertRedirect('/settings/company');

    $configured = Company::factory()->create([
        'cdt_pem_path' => 'tenants/1/cert.pem',
        'sunat_sol_user' => 'FACTURAD',
    ]);
    $user2 = User::factory()->create(['company_id' => $configured->id, 'role' => 'admin']);

    $this->actingAs($user2)
        ->get('/_test/company-configured-check')
        ->assertOk();
});
