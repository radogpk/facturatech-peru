<?php

use App\Http\Resources\InvoiceApiResource;
use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Notifications\InvoiceSentToCustomer;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function deliveryInvoice(array $customer, int $itemCount = 1, string $env = 'prod'): Invoice
{
    Storage::fake('local');
    $company = Company::factory()->create(['razon_social' => 'POLLERIA EL SABOR SAC', 'nombre_comercial' => 'El Sabor', 'sunat_env' => $env]);
    $client = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, ...$customer]);
    $xmlPath = "cpe/{$company->id}/2026/12/{$company->ruc}-03-B001-1.xml";
    Storage::disk('local')->put($xmlPath, '<Invoice>xml</Invoice>');

    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'sunat_env' => $env, 'customer_id' => $client->id, 'doc_type' => '03', 'series' => 'B001', 'number' => 1,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 42.37, 'igv' => 7.63, 'total' => 50.00, 'hash_cpe' => 'HASH123', 'qr_payload' => '20600123456|03|B001|1|7.63|50.00',
        'xml_path' => $xmlPath, 'sunat_status' => 'pending_send', 'next_retry_at' => now(), 'public_token' => Str::random(48),
    ]);
    foreach (range(1, $itemCount) as $i) {
        $invoice->items()->create([
            'unit_code' => 'NIU', 'description' => "Pollo a la brasa 1/4 con papas y ensalada número {$i}", 'quantity' => 1,
            'unit_value' => 42.37, 'unit_price' => 50.00, 'igv_type' => '10', 'igv_amount' => 7.63, 'line_total' => 50.00,
        ]);
    }

    return $invoice;
}

function acceptingGateway(): SunatGatewayInterface
{
    return new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'Aceptada', 'CDR');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            throw new LogicException('unused');
        }
    };
}

test('ticket format renders an 80 mm PDF whose height grows with the items', function () {
    $short = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES']);

    $response = $this->get("/p/{$short->public_token}/pdf?format=ticket")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($response->headers->get('content-disposition'))->toContain('-ticket.pdf');

    $mediaBox = fn (string $pdf) => preg_match('#/MediaBox \[0\.000 0\.000 ([\d.]+) ([\d.]+)\]#', $pdf, $m) ? [(float) $m[1], (float) $m[2]] : null;
    [$width, $shortHeight] = $mediaBox($response->getContent());
    expect($width)->toBe(226.77);

    $long = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678913', 'name' => 'LUIS PEREZ'], itemCount: 12);
    $longPdf = $this->get("/p/{$long->public_token}/pdf?format=ticket")->getContent();
    [, $longHeight] = $mediaBox($longPdf);
    expect($longHeight)->toBeGreaterThan($shortHeight)
        ->and($longPdf)->toContain('/Count 1'); // a long order still prints on a single strip

    // Unknown formats fall back to A4 (595.28 pt wide).
    [$a4Width] = $mediaBox($this->get("/p/{$short->public_token}/pdf?format=otro")->getContent());
    expect($a4Width)->toBe(595.28);
});

test('the customer gets an email with the receipt link once SUNAT accepts it', function () {
    Notification::fake();
    $invoice = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES', 'email' => 'ana@correo.pe']);

    (new SendInvoiceToSunatJob($invoice->id))->handle(acceptingGateway());

    Notification::assertSentTo(new AnonymousNotifiable, InvoiceSentToCustomer::class, function (InvoiceSentToCustomer $notification, array $channels, AnonymousNotifiable $notifiable) use ($invoice) {
        $mail = $notification->toMail($notifiable);

        return $notifiable->routes['mail'] === 'ana@correo.pe'
            && $mail->subject === 'Boleta de venta electrónica B001-00000001 de El Sabor'
            && $mail->actionUrl === route('public.invoices.show', $invoice->public_token);
    });
});

test('no email for customers without an address or for the anonymous walk-in customer', function () {
    Notification::fake();

    $noEmail = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES']);
    (new SendInvoiceToSunatJob($noEmail->id))->handle(acceptingGateway());

    $walkIn = deliveryInvoice(['doc_type' => '0', 'doc_number' => '00000000', 'name' => 'CLIENTES VARIOS', 'email' => 'caja@pollerias.pe']);
    (new SendInvoiceToSunatJob($walkIn->id))->handle(acceptingGateway());

    Notification::assertSentTimes(InvoiceSentToCustomer::class, 0);
});

test('test documents from SUNAT beta are never emailed to the customer', function () {
    Notification::fake();
    $invoice = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES', 'email' => 'ana@correo.pe'], env: 'beta');

    (new SendInvoiceToSunatJob($invoice->id))->handle(acceptingGateway());

    expect($invoice->fresh()->sunat_status)->toBe('accepted');
    Notification::assertSentTimes(InvoiceSentToCustomer::class, 0);
});

test('api responses link the ticket format', function () {
    $invoice = deliveryInvoice(['doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES']);

    expect(InvoiceApiResource::present($invoice)['links']['ticket'])
        ->toBe(route('public.invoices.pdf', [$invoice->public_token, 'format' => 'ticket']));
});
