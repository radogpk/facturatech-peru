<?php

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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    app()->instance(SunatGatewayInterface::class, new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<x/>', 'H', 'Q');
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'ok');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'ok');
        }
    });

    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc', 'monthly_quota' => 2, 'sunat_env' => 'prod']);
    $this->user = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    foreach ([['03', 'B001'], ['07', 'BC01']] as [$docType, $prefix]) {
        Series::create(['company_id' => $this->company->id, 'doc_type' => $docType, 'prefix' => $prefix, 'current_number' => 0]);
    }
    $this->customer = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '1', 'doc_number' => '45678912']);
});

function quotaBoleta(): array
{
    return [
        'doc_type' => '03',
        'customer_id' => test()->customer->id,
        'items' => [['unit_code' => 'NIU', 'description' => 'Pollo', 'quantity' => 1, 'unit_price' => 20, 'igv_type' => '10']],
    ];
}

test('issuing stops at the monthly quota on web and api, but credit notes are still allowed', function () {
    $this->withoutVite();
    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertRedirect();
    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertRedirect();

    $this->actingAs($this->user)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('plan.used', 2)->where('plan.quota', 2));

    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertSessionHasErrors('plan');
    expect(Invoice::where('doc_type', '03')->count())->toBe(2);

    $first = Invoice::where('doc_type', '03')->orderBy('id')->first();
    $first->update(['sunat_status' => 'accepted']);
    $this->actingAs($this->user)->post("/invoices/{$first->id}/credit-notes", ['reason_code' => '01', 'reason_desc' => 'ANULACION'])
        ->assertRedirect();
    expect(Invoice::where('doc_type', '07')->count())->toBe(1);

    [, $plain] = ApiToken::issue($this->company, 'App');
    auth()->logout();
    $this->withToken($plain)->postJson('/api/v1/invoices', [
        'external_id' => 'PED-Q', 'doc_type' => '03',
        'items' => [['description' => 'Pollo', 'quantity' => 1, 'unit_price' => 20]],
    ])->assertStatus(422)->assertJsonValidationErrors('plan');
});

test('documents from previous months do not count against the quota', function () {
    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertRedirect();
    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertRedirect();
    Invoice::query()->update(['issued_at' => now()->subMonthNoOverflow()->startOfMonth()]);

    $this->actingAs($this->user)->post('/invoices', quotaBoleta())->assertRedirect()->assertSessionHasNoErrors();
});

test('platform admin sets or removes a company plan limit', function () {
    $operator = User::factory()->create();
    $operator->forceFill(['is_platform_admin' => true])->save();

    $this->actingAs($operator)->post("/platform/companies/{$this->company->id}/quota", ['monthly_quota' => 0])
        ->assertSessionHasErrors('monthly_quota');
    $this->actingAs($operator)->post("/platform/companies/{$this->company->id}/quota", ['monthly_quota' => 500])->assertRedirect();
    expect($this->company->fresh()->monthly_quota)->toBe(500);

    $this->actingAs($operator)->post("/platform/companies/{$this->company->id}/quota", ['monthly_quota' => null])->assertRedirect();
    expect($this->company->fresh()->monthly_quota)->toBeNull();

    $this->actingAs($this->user)->post("/platform/companies/{$this->company->id}/quota", ['monthly_quota' => 99999])->assertForbidden();
});
