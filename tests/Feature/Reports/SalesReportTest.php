<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function reportInvoice(Company $company, array $attributes, array $lines = []): Invoice
{
    static $number = 0;
    $number++;
    $customer = Customer::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '45678912'],
        ['name' => $attributes['customer_name'] ?? 'Ana Torres'],
    );
    unset($attributes['customer_name']);

    $invoice = Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => $number,
        'issue_date' => '2026-11-15', 'issued_at' => '2026-11-15 10:00:00', 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'accepted', 'public_token' => 'rep'.$number.uniqid(),
    ], $attributes));

    foreach ($lines ?: [['igv_type' => '10', 'line_total' => $invoice->total, 'igv_amount' => $invoice->igv]] as $line) {
        $invoice->items()->create(array_merge([
            'unit_code' => 'NIU', 'description' => 'Item', 'quantity' => 1, 'unit_value' => 1, 'unit_price' => $line['line_total'],
        ], $line));
    }

    return $invoice;
}

beforeEach(function () {
    $this->company = Company::factory()->create(['ruc' => '20600123456']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
});

test('summary nets credit notes and excludes documents not accepted by SUNAT', function () {
    $this->withoutVite();
    $factura = reportInvoice($this->company, ['doc_type' => '01', 'series' => 'F001', 'subtotal' => 200, 'igv' => 36, 'total' => 236]);
    reportInvoice($this->company, ['doc_type' => '03']);
    reportInvoice($this->company, ['doc_type' => '03', 'sunat_status' => 'rejected']);
    reportInvoice($this->company, ['doc_type' => '07', 'series' => 'FC01', 'subtotal' => 50, 'igv' => 9, 'total' => 59, 'related_invoice_id' => $factura->id]);
    reportInvoice($this->company, ['doc_type' => '03', 'issue_date' => '2026-10-31']);
    reportInvoice(Company::factory()->create(), ['doc_type' => '03']);

    $this->actingAs($this->admin)->get('/reports/sales?month=2026-11')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Reports/Sales')
            ->where('summary.month', '2026-11')
            ->where('summary.facturas.count', 1)
            ->where('summary.boletas.count', 1)
            ->where('summary.credit_notes.total', 59)
            ->where('summary.net.total', 295)
            ->where('summary.net.igv', 45)
            ->where('summary.not_valid_count', 1));
});

test('csv export lists every document of the month with signed amounts and tax breakdown', function () {
    $factura = reportInvoice($this->company, ['doc_type' => '01', 'series' => 'F001', 'subtotal' => 150, 'igv' => 18, 'total' => 168], [
        ['igv_type' => '10', 'line_total' => 118, 'igv_amount' => 18],
        ['igv_type' => '20', 'line_total' => 50, 'igv_amount' => 0],
    ]);
    reportInvoice($this->company, ['doc_type' => '07', 'series' => 'FC01', 'subtotal' => 100, 'igv' => 18, 'total' => 118,
        'related_invoice_id' => $factura->id, 'credit_note_reason_code' => '07']);

    $response = $this->actingAs($this->admin)->get('/reports/sales/export?month=2026-11');
    $response->assertOk()->assertDownload('ventas-20600123456-2026-11.csv');

    $csv = $response->streamedContent();
    expect($csv)->toStartWith("\xEF\xBB\xBF");
    $rows = array_map('str_getcsv', array_filter(explode("\n", substr($csv, 3))));

    expect($rows)->toHaveCount(3)
        ->and($rows[0][0])->toBe('Fecha emisión')
        ->and(array_slice($rows[1], 7, 5))->toBe(['100.00', '50.00', '0.00', '18.00', '168.00'])
        ->and(array_slice($rows[2], 7, 5))->toBe(['-100.00', '0.00', '0.00', '-18.00', '-118.00'])
        ->and($rows[2][13])->toBe("01-F001-{$factura->number}")
        ->and($rows[2][14])->toBe('07');
});

test('csv neutralizes spreadsheet formulas in customer names', function () {
    reportInvoice($this->company, ['customer_name' => '=HYPERLINK("http://malo")']);

    $csv = $this->actingAs($this->admin)->get('/reports/sales/export?month=2026-11')->streamedContent();

    expect($csv)->toContain("'=HYPERLINK");
});

test('only company admins can see or export the report', function () {
    $cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);

    $this->actingAs($cashier)->get('/reports/sales')->assertForbidden();
    $this->actingAs($cashier)->get('/reports/sales/export')->assertForbidden();
    $this->actingAs($this->admin)->get('/reports/sales/export?month=noviembre')->assertSessionHasErrors('month');
});
