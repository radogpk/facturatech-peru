<?php

use App\Jobs\SendInvoiceToSunatJob;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    $this->gateway = new class implements SunatGatewayInterface
    {
        /** @var list<string> environment of the company each send was made for */
        public array $sentTo = [];

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<Invoice>signed</Invoice>', 'HASH', "{$company->ruc}|{$payload['series']}|{$payload['number']}");
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            $this->sentTo[] = $company->sunat_env;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado', cdrZip: 'CDR');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptado');
        }
    };
    app()->instance(SunatGatewayInterface::class, $this->gateway);

    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc', 'sunat_env' => 'beta']);
    $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    foreach ([['03', 'B001'], ['07', 'BC01']] as [$docType, $prefix]) {
        Series::create(['company_id' => $this->company->id, 'doc_type' => $docType, 'prefix' => $prefix, 'current_number' => 0]);
    }
    $this->customer = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '1', 'doc_number' => '45678912']);
});

function issueBoleta(object $test, float $price = 50): Invoice
{
    $test->actingAs($test->user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $test->customer->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Menú', 'quantity' => 1, 'unit_price' => $price, 'igv_type' => '10']],
    ])->assertSessionHasNoErrors();

    return Invoice::withoutGlobalScopes()->latest('id')->first();
}

function switchCompanyTo(object $test, string $env, array $seriesNumbers = []): void
{
    $company = $test->company->fresh();
    // Like the settings form, send the counters currently shown for every series.
    $shown = Series::withoutGlobalScopes()->where('company_id', $company->id)->pluck('current_number', 'id')->map(fn ($n) => (string) $n)->all();
    $test->actingAs($test->user)->post('/settings/company', [
        'ruc' => $company->ruc, 'razon_social' => $company->razon_social, 'direccion' => $company->direccion,
        'ubigeo' => $company->ubigeo, 'sunat_sol_user' => $company->sunat_sol_user, 'sunat_env' => $env,
        'series_numbers' => array_replace($shown, $seriesNumbers),
    ])->assertSessionHasNoErrors();
}

test('production numbering starts at 1 after beta tests, and test documents are kept apart', function () {
    $testOne = issueBoleta($this);
    $testTwo = issueBoleta($this);
    expect([$testOne->number, $testTwo->number])->toBe([1, 2])
        ->and($testOne->sunat_env)->toBe('beta')
        ->and($testOne->xml_path)->toContain('/beta/');

    switchCompanyTo($this, 'prod');
    $real = issueBoleta($this, 80);

    expect($real)->series->toBe('B001')->number->toBe(1)->sunat_env->toBe('prod')
        ->and($real->xml_path)->not->toContain('/beta/')
        ->and(Storage::disk('local')->exists($testOne->xml_path))->toBeTrue()  // the real B001-1 did not overwrite the test one
        ->and($this->company->fresh()->monthlyUsage())->toBe(1)
        ->and(SalesReport::forMonth($this->company->fresh(), now()->format('Y-m'))->invoices()->pluck('id')->all())->toBe([$real->id]);

    // Back to beta for more tests: numbering continues after the earlier test documents.
    switchCompanyTo($this, 'beta');
    expect(issueBoleta($this)->number)->toBe(3);
});

test('a merchant coming from another system continues its numbering in production', function () {
    issueBoleta($this);
    switchCompanyTo($this, 'prod');
    $b001 = Series::withoutGlobalScopes()->where('company_id', $this->company->id)->where('prefix', 'B001')->value('id');

    // After switching, the owner types the last number used in the old system.
    switchCompanyTo($this, 'prod', [$b001 => '1450']);

    expect(issueBoleta($this)->number)->toBe(1451);
});

test('a test document still queued when the company goes to production is sent to SUNAT beta', function () {
    $queued = issueBoleta($this);
    switchCompanyTo($this, 'prod');
    $real = issueBoleta($this);

    (new SendInvoiceToSunatJob($queued->id))->handle($this->gateway);
    (new SendInvoiceToSunatJob($real->id))->handle($this->gateway);

    expect($this->gateway->sentTo)->toBe(['beta', 'prod'])
        ->and($this->company->fresh()->sunat_env)->toBe('prod')
        ->and($queued->fresh()->cdr_path)->toBe(dirname($queued->xml_path).'/R-'.pathinfo($queued->xml_path, PATHINFO_FILENAME).'.zip')
        ->and($queued->fresh()->cdr_path)->not->toBe($real->fresh()->cdr_path);
});

test('a credit note cannot cross environments', function () {
    $test = issueBoleta($this);
    (new SendInvoiceToSunatJob($test->id))->handle($this->gateway);
    switchCompanyTo($this, 'prod');

    $this->actingAs($this->user)->post("/invoices/{$test->id}/credit-notes", ['reason_code' => '01', 'reason_desc' => 'ANULACION'])
        ->assertSessionHasErrors(['related_invoice_id' => 'Ese comprobante es de prueba (beta): no se le puede emitir una Nota de Crédito en producción.']);
});

test('the environment of an issued document cannot be changed', function () {
    $test = issueBoleta($this);

    expect(fn () => $test->update(['sunat_env' => 'prod']))->toThrow(LogicException::class);
});
