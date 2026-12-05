<?php

use App\Models\ApiToken;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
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
        public array $payloads = [];

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            $this->payloads[] = $payload;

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

    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc']);
    $this->user = User::factory()->create(['company_id' => $this->company->id]);
    foreach ([['03', 'B001'], ['07', 'BC01']] as [$docType, $prefix]) {
        Series::create(['company_id' => $this->company->id, 'doc_type' => $docType, 'prefix' => $prefix, 'current_number' => 0]);
    }
    $customer = Customer::factory()->create(['company_id' => $this->company->id, 'doc_type' => '1', 'doc_number' => '45678912']);

    $this->actingAs($this->user)->post('/invoices', [
        'doc_type' => '03',
        'customer_id' => $customer->id,
        'items' => [
            ['unit_code' => 'NIU', 'description' => 'Pollo 1/4', 'quantity' => 3, 'unit_price' => 18.00, 'igv_type' => '10'],
            ['unit_code' => 'NIU', 'description' => 'Gaseosa', 'quantity' => 2, 'unit_price' => 5.00, 'igv_type' => '10'],
        ],
    ])->assertRedirect();

    $this->boleta = Invoice::where('series', 'B001')->sole();
    $this->boleta->update(['sunat_status' => 'accepted']);
    $this->pollo = $this->boleta->items()->where('description', 'Pollo 1/4')->sole();
    $this->gaseosa = $this->boleta->items()->where('description', 'Gaseosa')->sole();
});

function returnItems(array $quantities): array
{
    return [
        'reason_code' => '07',
        'reason_desc' => 'DEVOLUCION POR ITEM',
        'items' => collect($quantities)->map(fn ($qty, $lineId) => ['line_id' => $lineId, 'quantity' => $qty])->values()->all(),
    ];
}

test('partial return credits only the given quantities and links each line to the original', function () {
    $this->actingAs($this->user)
        ->post("/invoices/{$this->boleta->id}/credit-notes", returnItems([$this->pollo->id => 1]))
        ->assertRedirect();

    $note = Invoice::where('series', 'BC01')->sole();
    expect($note->total)->toBe(18.0)
        ->and($note->credit_note_reason_code)->toBe('07')
        ->and($note->items)->toHaveCount(1)
        ->and($note->items->first()->source_item_id)->toBe($this->pollo->id)
        ->and((float) $note->items->first()->quantity)->toBe(1.0);

    $payload = collect(app(SunatGatewayInterface::class)->payloads)->last();
    expect($payload['doc_type'])->toBe('07')
        ->and($payload['related_series_number'])->toBe("B001-{$this->boleta->number}")
        ->and($payload['items'])->toHaveCount(1);
});

test('returns accumulate per line and can never exceed what was sold', function () {
    $url = "/invoices/{$this->boleta->id}/credit-notes";

    $this->actingAs($this->user)->post($url, returnItems([$this->pollo->id => 2]))->assertRedirect();
    $this->actingAs($this->user)->post($url, returnItems([$this->pollo->id => 2]))->assertSessionHasErrors('items');
    $this->actingAs($this->user)->post($url, returnItems([$this->pollo->id => 1, $this->gaseosa->id => 2]))->assertRedirect();

    expect(Invoice::where('series', 'BC01')->count())->toBe(2)
        ->and(Invoice::where('series', 'BC01')->sum('total'))->toEqual(64.0);

    $this->actingAs($this->user)->get("/invoices/{$this->boleta->id}")
        ->assertInertia(fn (Assert $page) => $page
            ->has('creditNotes', 2)
            ->where('creditBalance.can_issue_full', false)
            ->where('creditBalance.can_issue_partial', false)
            ->where('creditBalance.lines.0.remaining', 0)
            ->where('creditBalance.lines.1.remaining', 0));

    $this->actingAs($this->user)->post($url, returnItems([$this->gaseosa->id => 1]))->assertSessionHasErrors('items');
});

test('full annulment is blocked after a partial return, and partial returns are blocked after annulment', function () {
    $url = "/invoices/{$this->boleta->id}/credit-notes";

    $this->actingAs($this->user)->post($url, returnItems([$this->gaseosa->id => 1]))->assertRedirect();
    $this->actingAs($this->user)->post($url, ['reason_code' => '01', 'reason_desc' => 'ANULACION'])
        ->assertSessionHasErrors('related_invoice_id');

    // SUNAT rejected that partial note: it no longer counts, so the document can be annulled in full.
    Invoice::where('series', 'BC01')->update(['sunat_status' => 'rejected']);
    $this->actingAs($this->user)->post($url, ['reason_code' => '01', 'reason_desc' => 'ANULACION'])->assertRedirect();

    $this->actingAs($this->user)->post($url, returnItems([$this->pollo->id => 1]))
        ->assertSessionHasErrors('related_invoice_id');
});

test('partial return rejects empty quantities and lines from another document', function () {
    $url = "/invoices/{$this->boleta->id}/credit-notes";
    $otherDocumentLine = InvoiceItem::query()->where('invoice_id', '!=', $this->boleta->id)->value('id') ?? 999999;

    $this->actingAs($this->user)->post($url, ['reason_code' => '07', 'reason_desc' => 'X'])->assertSessionHasErrors('items');
    $this->actingAs($this->user)->post($url, returnItems([$this->pollo->id => 0]))->assertSessionHasErrors('items');
    $this->actingAs($this->user)->post($url, returnItems([$otherDocumentLine => 1]))->assertSessionHasErrors('items');

    expect(Invoice::where('series', 'BC01')->count())->toBe(0);
});

test('legacy credit notes without line links count as a full annulment', function () {
    Invoice::withoutGlobalScopes()->create([
        'company_id' => $this->company->id, 'customer_id' => $this->boleta->customer_id, 'doc_type' => '07', 'series' => 'BC01', 'number' => 99,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 10, 'igv' => 1.8, 'total' => 11.8, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'accepted', 'public_token' => 'legacy-nc', 'related_invoice_id' => $this->boleta->id,
        'credit_note_reason_code' => '07', 'credit_note_reason_desc' => 'DEVOLUCION',
    ]);

    $this->actingAs($this->user)->post("/invoices/{$this->boleta->id}/credit-notes", returnItems([$this->pollo->id => 1]))
        ->assertSessionHasErrors('related_invoice_id');
});

test('api partial return uses line ids from the invoice response', function () {
    [, $plain] = ApiToken::issue($this->company, 'App delivery');
    auth()->logout();

    $lines = $this->withToken($plain)->getJson("/api/v1/invoices/{$this->boleta->id}")
        ->assertOk()
        ->json('data.items');
    expect($lines)->toHaveCount(2);

    $this->withToken($plain)->postJson("/api/v1/invoices/{$this->boleta->id}/credit-notes", [
        'external_id' => 'DEV-1',
        'reason_code' => '07',
        'reason_desc' => 'DEVOLUCION POR ITEM',
        'items' => [['line_id' => $lines[1]['line_id'], 'quantity' => 1]],
    ])->assertCreated()
        ->assertJsonPath('data.total', 5)
        ->assertJsonPath('data.items.0.source_line_id', $lines[1]['line_id']);

    $this->withToken($plain)->postJson("/api/v1/invoices/{$this->boleta->id}/credit-notes", [
        'external_id' => 'DEV-2', 'reason_code' => '07', 'reason_desc' => 'X',
    ])->assertStatus(422)->assertJsonValidationErrors('items');
});
