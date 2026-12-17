<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\Tenancy\Services\CertificateService;
use App\Support\CertificateVault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function makeTestCertAndKey(string $cn = '20111111111'): array
{
    $sslOptions = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $csrOptions = [];
    $cnfPath = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
    if (! getenv('OPENSSL_CONF') && is_file($cnfPath)) {
        $sslOptions['config'] = $cnfPath;
        $csrOptions['config'] = $cnfPath;
    }

    $privkey = openssl_pkey_new($sslOptions);
    $csr = openssl_csr_new(['commonName' => $cn], $privkey, $csrOptions);
    $x509 = openssl_csr_sign($csr, null, $privkey, 365, $csrOptions);
    openssl_pkey_export($privkey, $privPem, null, $sslOptions);
    openssl_x509_export($x509, $certPem);

    return ['pkey' => $privPem, 'cert' => $certPem, 'resource_key' => $privkey, 'resource_cert' => $x509];
}

function makeTestPkcs12(string $password): string
{
    $pair = makeTestCertAndKey();
    openssl_pkcs12_export($pair['resource_cert'], $pfxOut, $pair['resource_key'], $password);

    return $pfxOut;
}

test('installFromPkcs12 converts pfx to private pem and records expiry', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);
    $pfx = makeTestPkcs12('secret123');

    $expiresAt = $service->installFromPkcs12($company, $pfx, 'secret123');
    $company->refresh();

    expect($company->cdt_pem_path)->toBe("tenants/{$company->id}/cert.pem.enc")
        ->and($expiresAt->isFuture())->toBeTrue();

    $stored = Storage::disk('local')->get($company->cdt_pem_path);
    expect($stored)->not->toContain('PRIVATE KEY')
        ->and($stored)->not->toContain('CERTIFICATE');

    $pem = CertificateVault::get($company->cdt_pem_path);
    expect($pem)->toContain('BEGIN PRIVATE KEY')
        ->and($pem)->toContain('BEGIN CERTIFICATE');
});

test('certificate vault still reads legacy plain PEM files', function () {
    Storage::fake('local');
    $pair = makeTestCertAndKey();
    $plain = $pair['pkey']."\n".$pair['cert'];
    Storage::disk('local')->put('tenants/legacy/cert.pem', $plain);

    expect(CertificateVault::get('tenants/legacy/cert.pem'))->toBe($plain)
        ->and(CertificateVault::get(null))->toBeNull()
        ->and(CertificateVault::get('tenants/missing/cert.pem'))->toBeNull();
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

test('installFromPem rejects mismatched certificate and private key pair', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $service = app(CertificateService::class);

    $pairA = makeTestCertAndKey('20111111111');
    $pairB = makeTestCertAndKey('20222222222');
    $mismatchedPem = $pairA['pkey']."\n".$pairB['cert'];

    expect(fn () => $service->installFromPem($company, $mismatchedPem))
        ->toThrow(ValidationException::class);

    expect($company->fresh()->cdt_pem_path)->toBeNull();
});

test('company settings update rolls back atomically on invalid pfx and rejects duplicate ruc', function () {
    Storage::fake('local');

    Company::factory()->create(['ruc' => '20999888777']);
    $company = Company::factory()->create([
        'ruc' => '20100000001',
        'razon_social' => 'ORIGINAL SAC',
        'sunat_sol_user' => 'ORIGINALUSER',
        'cdt_pem_path' => null,
    ]);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    // Duplicate RUC validation
    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => '20999888777',
            'razon_social' => 'DUPLICATE RUC SAC',
            'direccion' => 'AV. LIMA 100',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'FACTURAD',
            'sunat_env' => 'beta',
        ])
        ->assertSessionHasErrors('ruc');

    // Invalid PFX rolls back company fields and does not seed series
    $invalidPfx = UploadedFile::fake()->createWithContent('bad.pfx', makeTestPkcs12('correct-pass'));
    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => '20600123456',
            'razon_social' => 'SHOULD ROLLBACK SAC',
            'direccion' => 'AV. WILSON 1020 LIMA',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'NEWUSER',
            'sunat_env' => 'beta',
            'cdt_file' => $invalidPfx,
            'cdt_password' => 'wrong-pass',
        ])
        ->assertSessionHasErrors('cdt_file');

    $company->refresh();
    expect($company->ruc)->toBe('20100000001')
        ->and($company->razon_social)->toBe('ORIGINAL SAC')
        ->and($company->sunat_sol_user)->toBe('ORIGINALUSER')
        ->and($company->series()->count())->toBe(0);
});

test('newly registered user without company can view settings and complete initial onboarding atomically', function () {
    Storage::fake('local');

    $this->post('/register', [
        'name' => 'Nuevo Emisor',
        'email' => 'nuevo@techstore.pe',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect('/dashboard');

    $user = User::where('email', 'nuevo@techstore.pe')->firstOrFail();
    expect($user->company_id)->toBeNull();

    $this->actingAs($user)
        ->get('/settings/company')
        ->assertOk();

    // Failed onboarding with mismatched PEM must roll back company creation and leave company_id null
    $pairA = makeTestCertAndKey('20600777888');
    $pairB = makeTestCertAndKey('20600999000');
    $badPemFile = UploadedFile::fake()->createWithContent('bad.pem', $pairA['pkey']."\n".$pairB['cert']);

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20600777888',
            'razon_social' => 'MI TIENDA TECH SAC',
            'direccion' => 'JR. CAMANA 450',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => 'moddatos',
            'sunat_env' => 'beta',
            'cdt_file' => $badPemFile,
        ])
        ->assertSessionHasErrors('cdt_file');

    expect($user->fresh()->company_id)->toBeNull()
        ->and(Company::where('ruc', '20600777888')->exists())->toBeFalse();

    // Valid onboarding creates company, links user as admin, installs CDT, and seeds series
    $goodPfx = UploadedFile::fake()->createWithContent('good.pfx', makeTestPkcs12('clave123'));
    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20600777888',
            'razon_social' => 'MI TIENDA TECH SAC',
            'direccion' => 'JR. CAMANA 450',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => 'moddatos',
            'sunat_env' => 'beta',
            'cdt_file' => $goodPfx,
            'cdt_password' => 'clave123',
        ])
        ->assertRedirect('/settings/company');

    $user->refresh();
    expect($user->company_id)->not->toBeNull()
        ->and($user->role)->toBe('admin')
        ->and($user->company->ruc)->toBe('20600777888')
        ->and($user->company->cdt_pem_path)->not->toBeNull()
        ->and($user->company->series()->count())->toBe(4)
        ->and(
            Customer::withoutGlobalScopes()
                ->where('company_id', $user->company_id)
                ->where('doc_type', '0')
                ->where('doc_number', '00000000')
                ->where('name', 'CLIENTES VARIOS')
                ->exists()
        )->toBeTrue();

    $this->actingAs($user)->get('/customers')->assertOk();
    $this->actingAs($user)->get('/invoices')->assertOk();
});

test('onboarding requires initial sol password and allows setting initial correlatives only on unused series', function () {
    Storage::fake('local');

    $this->post('/register', [
        'name' => 'Operador Inicial',
        'email' => 'inicial@techstore.pe',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect('/dashboard');

    $user = User::where('email', 'inicial@techstore.pe')->firstOrFail();

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20601112223',
            'razon_social' => 'INICIAL TECH SAC',
            'direccion' => 'AV. AREQUIPA 200',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => '',
            'sunat_env' => 'beta',
        ])
        ->assertSessionHasErrors('sunat_sol_pass');

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20601112223',
            'razon_social' => 'INICIAL TECH SAC',
            'direccion' => 'AV. AREQUIPA 200',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_sol_pass' => 'moddatos',
            'sunat_env' => 'beta',
        ])
        ->assertRedirect('/settings/company');

    $user->refresh();
    $f001 = $user->company->series()->where('prefix', 'F001')->firstOrFail();
    $b001 = $user->company->series()->where('prefix', 'B001')->firstOrFail();

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20601112223',
            'razon_social' => 'INICIAL TECH SAC',
            'direccion' => 'AV. AREQUIPA 200',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_env' => 'beta',
            'series_numbers' => [
                $f001->id => 120,
                $b001->id => 45,
            ],
        ])
        ->assertRedirect('/settings/company');

    expect($f001->fresh()->current_number)->toBe(120)
        ->and($b001->fresh()->current_number)->toBe(45);

    $customer = Customer::withoutGlobalScopes()
        ->where('company_id', $user->company_id)
        ->firstOrFail();

    Invoice::withoutGlobalScopes()->create([
        'company_id' => $user->company_id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 121,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH-INIT',
        'qr_payload' => 'QR-INIT',
        'xml_path' => 'cpe/init.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-init-correlative',
    ]);

    $this->actingAs($user)
        ->post('/settings/company', [
            'ruc' => '20601112223',
            'razon_social' => 'INICIAL TECH SAC',
            'direccion' => 'AV. AREQUIPA 200',
            'ubigeo' => '150101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_env' => 'beta',
            'series_numbers' => [
                $f001->id => 999,
            ],
        ])
        ->assertRedirect('/settings/company');

    expect($f001->fresh()->current_number)->toBe(120);
});

test('company settings validates INEI ubigeo, auto-fills location columns, and renders full emitter address on PDF and ticket', function () {
    $company = Company::factory()->create(['ubigeo' => '150101']);
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    // Unknown ubigeo is rejected
    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => $company->ruc,
            'razon_social' => 'TIENDA AYACUCHO SAC',
            'direccion' => 'JR. 28 DE JULIO 450',
            'ubigeo' => '999999',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_env' => 'beta',
        ])
        ->assertSessionHasErrors('ubigeo');

    // Valid Ayacucho ubigeo (050101) auto-populates departamento, provincia, distrito
    $this->actingAs($admin)
        ->post('/settings/company', [
            'ruc' => $company->ruc,
            'razon_social' => 'TIENDA AYACUCHO SAC',
            'direccion' => 'JR. 28 DE JULIO 450',
            'ubigeo' => '050101',
            'sunat_sol_user' => 'MODDATOS',
            'sunat_env' => 'beta',
        ])
        ->assertRedirect('/settings/company');

    $company->refresh();
    expect($company->ubigeo)->toBe('050101')
        ->and($company->departamento)->toBe('AYACUCHO')
        ->and($company->provincia)->toBe('HUAMANGA')
        ->and($company->distrito)->toBe('AYACUCHO')
        ->and($company->locationLabel())->toBe('AYACUCHO - HUAMANGA - AYACUCHO');

    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'doc_type' => '1',
        'doc_number' => '12345678',
    ]);
    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '03',
        'series' => 'B001',
        'number' => 1,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH-AYA',
        'qr_payload' => 'QR-AYA',
        'xml_path' => 'cpe/aya.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'tok-ayacucho-pdf',
    ]);
    $invoice->load(['company', 'customer', 'items', 'relatedInvoice']);

    $a4Html = view('pdf.invoice', ['invoice' => $invoice, 'qrDataUri' => 'data:image/png;base64,'])->render();
    $ticketHtml = view('pdf.ticket', ['invoice' => $invoice, 'qrDataUri' => 'data:image/png;base64,'])->render();

    expect($a4Html)->toContain('AYACUCHO - HUAMANGA - AYACUCHO')
        ->and($ticketHtml)->toContain('AYACUCHO - HUAMANGA - AYACUCHO');
});

test('installFromPkcs12 distinguishes wrong password from unsupported legacy OpenSSL algorithm', function () {
    $service = app(CertificateService::class);

    $unsupportedMsg = $service->pkcs12ErrorMessage('error:0308010C:digital envelope routines::unsupported');
    $wrongPassMsg = $service->pkcs12ErrorMessage('error:11800071:PKCS12 routines:PKCS12_parse:mac verify failure');

    expect($unsupportedMsg)->toContain('.pem')
        ->and($unsupportedMsg)->toContain('openssl pkcs12 -legacy -in cert.pfx -nodes -out cert.pem')
        ->and($wrongPassMsg)->toBe('No se pudo leer el certificado .pfx/.p12. Verifica la contraseña.');
});
