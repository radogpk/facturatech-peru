<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Quotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('public token downloads A4 PDF even while pending_send, but gates CDR until accepted', function () {
    Storage::fake('local');
    $company = Company::factory()->create(['ruc' => '20600123456', 'razon_social' => 'TECH STORE SAC']);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '6', 'doc_number' => '20100000001']);
    $xmlPath = "cpe/{$company->id}/2026/12/20600123456-01-F001-1.xml";
    Storage::disk('local')->put($xmlPath, '<Invoice>xml</Invoice>');

    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100.00,
        'igv' => 18.00,
        'total' => 118.00,
        'hash_cpe' => 'HASH123',
        'qr_payload' => '20600123456|01|F001|1|18.00|118.00|2026-12-01|6|20100000001|HASH123',
        'xml_path' => $xmlPath,
        'sunat_status' => 'pending_send',
        'public_token' => 'public-token-test-123',
    ]);
    $invoice->items()->create([
        'unit_code' => 'NIU', 'description' => 'SSD NVMe 1TB', 'quantity' => 1,
        'unit_value' => 100.00, 'unit_price' => 118.00, 'igv_type' => '10', 'igv_amount' => 18.00, 'line_total' => 118.00,
    ]);

    $pdfResponse = $this->get('/p/public-token-test-123/pdf')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect($pdfResponse->getContent())->toStartWith('%PDF-1.');

    $this->get('/p/public-token-test-123/cdr')->assertNotFound();

    $cdrPath = "cpe/{$company->id}/2026/12/R-20600123456-01-F001-1.zip";
    Storage::disk('local')->put($cdrPath, 'ZIP_CDR');
    $invoice->update(['sunat_status' => 'accepted', 'cdr_path' => $cdrPath]);

    $this->get('/p/public-token-test-123/cdr')->assertOk();
    $this->get('/p/public-token-test-123/xml')->assertOk();
});

test('public portal renders invoice without leaking company credentials and shows cdrReady state', function () {
    $this->withoutVite();
    Storage::fake('local');

    $company = Company::factory()->create([
        'ruc' => '20600123456',
        'razon_social' => 'TECH STORE SAC',
        'nombre_comercial' => 'TECH STORE',
        'direccion' => 'Av. Arequipa 123',
        'sunat_sol_user' => 'SECRETUSER',
        'sunat_sol_pass_enc' => 'SECRETPASS',
        'cdt_pem_path' => 'tenants/secret/cert.pem',
    ]);
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'doc_type' => '6',
        'doc_number' => '20100000001',
        'name' => 'CLIENTE SAC',
    ]);

    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => 2,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'operation_type' => '1001',
        'detraction_code' => '020',
        'detraction_percent' => 12.00,
        'detraction_amount' => 120.00,
        'detraction_account' => '00-000-999',
        'subtotal' => 847.46,
        'igv' => 152.54,
        'total' => 1000.00,
        'hash_cpe' => 'HASH456',
        'qr_payload' => '20600123456|01|F001|2|152.54|1000.00|2026-12-01|6|20100000001|HASH456',
        'xml_path' => "cpe/{$company->id}/2026/12/20600123456-01-F001-2.xml",
        'sunat_status' => 'pending_send',
        'public_token' => 'portal-tok-2',
    ]);
    $invoice->items()->create([
        'unit_code' => 'ZZ',
        'description' => 'Servicio técnico especializado',
        'quantity' => 1,
        'unit_value' => 847.46,
        'unit_price' => 1000.00,
        'igv_type' => '10',
        'igv_amount' => 152.54,
        'line_total' => 1000.00,
        'is_detraction_eligible' => true,
        'detraction_code' => '020',
    ]);

    $this->get('/p/portal-tok-2')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Public/InvoiceView', false)
            ->where('cdrReady', false)
            ->where('invoice.series', 'F001')
            ->where('invoice.company.ruc', '20600123456')
            ->where('invoice.company.razon_social', 'TECH STORE SAC')
            ->where('invoice.company.nombre_comercial', 'TECH STORE')
            ->where('invoice.company.direccion', 'Av. Arequipa 123')
            ->missing('invoice.company.sunat_sol_pass_enc')
            ->missing('invoice.company.sunat_sol_user')
            ->missing('invoice.company.cdt_pem_path')
            ->has('invoice.items', 1)
        );

    $pdfResponse = $this->get('/p/portal-tok-2/pdf')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($pdfResponse->getContent())->toStartWith('%PDF-1.');

    $this->get('/p/non-existent-token')->assertNotFound();
    $this->get('/p/non-existent-token/pdf')->assertNotFound();
});

test('public token downloads quotation A4 PDF and handles boleta and credit note PDFs', function () {
    $company = Company::factory()->create(['ruc' => '20600123456', 'razon_social' => 'TECH STORE SAC']);
    $customer = Customer::factory()->create(['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '12345678', 'name' => 'Juan Perez']);

    $quotation = Quotation::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'code' => 'COT-0001',
        'valid_until' => '2026-12-15',
        'currency' => 'PEN',
        'subtotal' => 254.24,
        'igv' => 45.76,
        'total' => 300.00,
        'notes' => 'Garantía 6 meses',
        'status' => 'sent',
        'public_token' => 'quote-public-token-1',
    ]);
    $quotation->items()->create([
        'unit_code' => 'NIU',
        'description' => 'Memoria RAM 16GB DDR5',
        'quantity' => 1,
        'unit_price' => 300.00,
        'igv_type' => '10',
        'line_total' => 300.00,
    ]);

    $quotePdf = $this->get('/q/quote-public-token-1/pdf')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
    expect($quotePdf->getContent())->toStartWith('%PDF-1.');

    $this->get('/q/unknown-token/pdf')->assertNotFound();

    $boleta = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '03',
        'series' => 'B001',
        'number' => 10,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100.00,
        'hash_cpe' => 'HASHB001',
        'qr_payload' => '20600123456|03|B001|10|15.25|100.00|2026-12-01|1|12345678|HASHB001',
        'xml_path' => 'cpe/boleta.xml',
        'sunat_status' => 'accepted',
        'public_token' => 'boleta-tok-1',
    ]);
    $boleta->items()->create([
        'unit_code' => 'NIU',
        'description' => 'Mouse Gamer',
        'quantity' => 1,
        'unit_value' => 84.75,
        'unit_price' => 100.00,
        'igv_type' => '10',
        'igv_amount' => 15.25,
        'line_total' => 100.00,
    ]);

    $creditNote = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '07',
        'series' => 'BC01',
        'number' => 1,
        'issue_date' => '2026-12-01',
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(7),
        'related_invoice_id' => $boleta->id,
        'credit_note_reason_code' => '01',
        'credit_note_reason_desc' => 'ANULACION DE LA OPERACION',
        'subtotal' => 84.75,
        'igv' => 15.25,
        'total' => 100.00,
        'hash_cpe' => 'HASHNC01',
        'qr_payload' => '20600123456|07|BC01|1|15.25|100.00|2026-12-01|1|12345678|HASHNC01',
        'xml_path' => 'cpe/nc.xml',
        'sunat_status' => 'pending_send',
        'public_token' => 'nc-tok-1',
    ]);
    $creditNote->items()->create([
        'unit_code' => 'NIU',
        'description' => 'Mouse Gamer',
        'quantity' => 1,
        'unit_value' => 84.75,
        'unit_price' => 100.00,
        'igv_type' => '10',
        'igv_amount' => 15.25,
        'line_total' => 100.00,
    ]);

    expect($this->get('/p/boleta-tok-1/pdf')->assertOk()->getContent())->toStartWith('%PDF-1.');
    expect($this->get('/p/nc-tok-1/pdf')->assertOk()->getContent())->toStartWith('%PDF-1.');
});
