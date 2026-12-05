<?php

use App\Jobs\DeliverInvoiceWebhookJob;
use App\Jobs\SendInvoiceToSunatJob;
use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Series;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Support\PublicUrlGuard;
use App\Support\TenantContext;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    $this->sunatOutcome = SunatSendOutcome::Accepted;
    $test = $this;
    app()->instance(SunatGatewayInterface::class, new class($test) implements SunatGatewayInterface
    {
        public function __construct(private $test) {}

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<Invoice>signed</Invoice>', 'HASH123', 'QR');
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult($this->test->sunatOutcome, $this->test->sunatOutcome === SunatSendOutcome::Rejected ? '2017' : '0', 'Respuesta SUNAT');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
    });
});

/** @return array{0: Company, 1: string} */
function apiCompanyWithToken(array $attributes = []): array
{
    $company = Company::factory()->create(array_merge(['cdt_pem_path' => 'tenants/x/cert.pem.enc'], $attributes));
    foreach ([['01', 'F001'], ['03', 'B001'], ['07', 'FC01'], ['07', 'BC01']] as [$docType, $prefix]) {
        Series::create(['company_id' => $company->id, 'doc_type' => $docType, 'prefix' => $prefix, 'current_number' => 0]);
    }
    [, $plain] = ApiToken::issue($company, 'App delivery');

    return [$company, $plain];
}

function boletaPayload(string $externalId = 'PED-1', array $overrides = []): array
{
    return array_merge([
        'external_id' => $externalId,
        'doc_type' => '03',
        'customer' => ['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'Ana Torres', 'phone' => '999888777'],
        'items' => [
            ['description' => 'Pollo a la brasa 1/4', 'quantity' => 2, 'unit_price' => 18.50],
            ['description' => 'Costo de envío', 'quantity' => 1, 'unit_price' => 5.00, 'unit_code' => 'ZZ'],
        ],
    ], $overrides);
}

test('api rejects missing, invalid and revoked tokens, and suspended companies', function () {
    [$company, $plain] = apiCompanyWithToken();

    $this->getJson('/api/v1/me')->assertStatus(401);
    $this->withToken('ft_not-a-real-token')->getJson('/api/v1/me')->assertStatus(401);
    $this->withToken($plain)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.ruc', $company->ruc)
        ->assertJsonPath('data.ready_to_issue', true);

    $company->update(['is_active' => false]);
    $this->withToken($plain)->getJson('/api/v1/me')->assertOk();
    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload())->assertStatus(403);
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);

    $company->update(['is_active' => true]);
    ApiToken::query()->update(['revoked_at' => now()]);
    $this->withToken($plain)->getJson('/api/v1/me')->assertStatus(401);
});

test('api issues a boleta, creates the customer, and dispatches the SUNAT job', function () {
    [$company, $plain] = apiCompanyWithToken();

    $response = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload())
        ->assertCreated()
        ->assertJsonPath('data.external_id', 'PED-1')
        ->assertJsonPath('data.channel', 'api')
        ->assertJsonPath('data.document_number', 'B001-1')
        ->assertJsonPath('data.total', 42)
        ->assertJsonPath('data.sunat.status', 'pending_send')
        ->assertJsonPath('data.sunat.is_final', false)
        ->assertJsonPath('data.customer.doc_number', '45678912')
        ->assertJsonPath('data.links.cdr', null);

    expect($response->json('data.links.pdf'))->toContain('/p/')
        ->and(Customer::withoutGlobalScopes()->where('company_id', $company->id)->where('doc_number', '45678912')->value('phone'))->toBe('999888777')
        ->and(app(TenantContext::class)->companyId)->toBeNull();

    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);
});

test('repeating the same external_id returns the same invoice without consuming a new number', function () {
    [, $plain] = apiCompanyWithToken();

    $first = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-77'))->assertCreated();
    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-77'))
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $first->json('data.id'));

    expect(Invoice::withoutGlobalScopes()->count())->toBe(1)
        ->and(Series::withoutGlobalScopes()->where('prefix', 'B001')->value('current_number'))->toBe(1);
    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);
});

test('boleta without customer uses CLIENTES VARIOS and factura requires a RUC customer', function () {
    [$company, $plain] = apiCompanyWithToken();

    $payload = boletaPayload('PED-2');
    unset($payload['customer']);
    $this->withToken($plain)->postJson('/api/v1/invoices', $payload)
        ->assertCreated()
        ->assertJsonPath('data.customer.name', 'CLIENTES VARIOS');

    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-3', ['doc_type' => '01']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('customer.doc_type');

    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-4', [
        'doc_type' => '01',
        'customer' => ['doc_type' => '6', 'doc_number' => '123', 'name' => 'Mala SAC'],
    ]))->assertStatus(422)->assertJsonValidationErrors('customer.doc_number');

    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-5', [
        'doc_type' => '01',
        'customer' => ['doc_type' => '6', 'doc_number' => '20555555555', 'name' => 'Empresa Cliente SAC'],
    ]))->assertCreated()->assertJsonPath('data.document_number', 'F001-1');

    $this->withToken($plain)->postJson('/api/v1/invoices', ['doc_type' => '03'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['external_id', 'items']);
});

test('api returns 409 when the company has no certificate yet', function () {
    [, $plain] = apiCompanyWithToken(['cdt_pem_path' => null]);

    $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload())->assertStatus(409);
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);
});

test('a token can only read and credit invoices of its own company', function () {
    [, $plainA] = apiCompanyWithToken();
    [, $plainB] = apiCompanyWithToken();

    $invoiceId = $this->withToken($plainA)->postJson('/api/v1/invoices', boletaPayload('PED-A'))->json('data.id');

    $this->withToken($plainB)->getJson("/api/v1/invoices/{$invoiceId}")->assertNotFound();
    $this->withToken($plainB)->postJson("/api/v1/invoices/{$invoiceId}/credit-notes", [
        'external_id' => 'NC-B', 'reason_code' => '01', 'reason_desc' => 'ANULACION',
    ])->assertNotFound();
    $this->withToken($plainB)->getJson('/api/v1/invoices?external_id=PED-A')->assertOk()->assertJsonCount(0, 'data');

    $this->withToken($plainA)->getJson('/api/v1/invoices?external_id=PED-A')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $invoiceId);
});

test('api credit note is idempotent and blocked until the original is accepted', function () {
    [, $plain] = apiCompanyWithToken();
    $invoiceId = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-9'))->json('data.id');
    $payload = ['external_id' => 'PED-9-NC', 'reason_code' => '01', 'reason_desc' => 'ANULACION DE LA OPERACION'];

    $this->withToken($plain)->postJson("/api/v1/invoices/{$invoiceId}/credit-notes", $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors('related_invoice_id');

    Invoice::withoutGlobalScopes()->whereKey($invoiceId)->update(['sunat_status' => 'accepted']);

    $created = $this->withToken($plain)->postJson("/api/v1/invoices/{$invoiceId}/credit-notes", $payload)
        ->assertCreated()
        ->assertJsonPath('data.doc_type', '07')
        ->assertJsonPath('data.document_number', 'BC01-1')
        ->assertJsonPath('data.related_invoice_id', $invoiceId);

    $this->withToken($plain)->postJson("/api/v1/invoices/{$invoiceId}/credit-notes", $payload)
        ->assertOk()
        ->assertJsonPath('data.id', $created->json('data.id'));
});

test('final SUNAT status triggers a signed webhook to the company integration', function () {
    Http::fake(['hooks.example.com/*' => Http::response(['ok' => true])]);
    [$company, $plain] = apiCompanyWithToken();
    $company->update(['webhook_url' => 'https://hooks.example.com/sunat', 'webhook_secret_enc' => 'whsec_test']);

    $invoiceId = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-W'))->json('data.id');

    (new SendInvoiceToSunatJob($invoiceId))->handle(app(SunatGatewayInterface::class));
    Queue::assertPushed(DeliverInvoiceWebhookJob::class, fn ($job) => $job->invoiceId === $invoiceId);

    (new DeliverInvoiceWebhookJob($invoiceId))->handle();

    Http::assertSent(function (HttpRequest $request) use ($invoiceId) {
        preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', $request->header('X-FacturaTech-Signature')[0] ?? '', $m);
        $expected = hash_hmac('sha256', "{$m[1]}.{$request->body()}", 'whsec_test');

        return $request->url() === 'https://hooks.example.com/sunat'
            && $request->header('X-FacturaTech-Event')[0] === 'invoice.accepted'
            && $request['data']['id'] === $invoiceId
            && $request['data']['sunat']['is_final'] === true
            && hash_equals($expected, $m[2]);
    });
});

test('webhook job throws on non-2xx so the queue retries it, and skips non-final invoices', function () {
    Http::fake(['hooks.example.com/*' => Http::response('down', 503)]);
    [$company, $plain] = apiCompanyWithToken();
    $company->update(['webhook_url' => 'https://hooks.example.com/sunat', 'webhook_secret_enc' => 'whsec_test']);
    $invoiceId = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-R'))->json('data.id');

    (new DeliverInvoiceWebhookJob($invoiceId))->handle();
    Http::assertNothingSent();

    Invoice::withoutGlobalScopes()->whereKey($invoiceId)->update(['sunat_status' => 'rejected']);
    expect(fn () => (new DeliverInvoiceWebhookJob($invoiceId))->handle())->toThrow(RuntimeException::class);
});

test('web users keep their own tenant scope after an api request in the same process', function () {
    [$companyA, $plainA] = apiCompanyWithToken();
    [$companyB] = apiCompanyWithToken();
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $this->withToken($plainA)->postJson('/api/v1/invoices', boletaPayload('PED-S'))->assertCreated();

    $this->actingAs($userB);
    expect(Invoice::count())->toBe(0)
        ->and(Invoice::withoutGlobalScopes()->where('company_id', $companyA->id)->count())->toBe(1);
});

test('webhook is not delivered when its domain now resolves to an internal address (DNS rebinding)', function () {
    Http::fake();
    [$company, $plain] = apiCompanyWithToken();
    $company->update(['webhook_url' => 'https://hooks.example.com/sunat', 'webhook_secret_enc' => 'whsec_test']);
    $invoiceId = $this->withToken($plain)->postJson('/api/v1/invoices', boletaPayload('PED-SSRF'))->json('data.id');
    Invoice::withoutGlobalScopes()->whereKey($invoiceId)->update(['sunat_status' => 'accepted']);

    foreach (['169.254.169.254', '10.0.0.5', '127.0.0.1', '100.64.1.1'] as $internalIp) {
        PublicUrlGuard::resolveUsing(fn () => [$internalIp]);
        expect(fn () => (new DeliverInvoiceWebhookJob($invoiceId))->handle())->toThrow(RuntimeException::class, 'dirección pública');
    }

    Http::assertNothingSent();
});
