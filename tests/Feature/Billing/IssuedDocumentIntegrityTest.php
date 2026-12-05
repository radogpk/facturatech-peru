<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function issuedInvoice(): Invoice
{
    $company = Company::factory()->create();
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000', 'name' => 'CLIENTES VARIOS']);
    $invoice = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => 7,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'HASH', 'qr_payload' => 'QR', 'xml_path' => 'x.xml',
        'sunat_status' => 'pending_send', 'public_token' => 'tok-integrity',
    ]);
    $invoice->items()->create([
        'unit_code' => 'NIU', 'description' => 'Pollo', 'quantity' => 1, 'unit_value' => 100, 'unit_price' => 118,
        'igv_type' => '10', 'igv_amount' => 18, 'line_total' => 118,
    ]);

    return $invoice;
}

test('the model refuses to change fiscal data or delete an issued document', function () {
    $invoice = issuedInvoice();

    expect(fn () => $invoice->update(['total' => 1]))->toThrow(LogicException::class, 'no se pueden modificar')
        ->and(fn () => $invoice->fresh()->delete())->toThrow(LogicException::class, 'nota de crédito');

    expect((float) $invoice->fresh()->total)->toBe(118.0);
});

test('the database itself blocks fiscal edits and deletes, even with raw queries', function () {
    $invoice = issuedInvoice();

    // Each attempt in its own savepoint: PostgreSQL aborts the surrounding transaction after an error.
    $attempt = fn (Closure $query) => fn () => DB::transaction($query);

    expect($attempt(fn () => DB::table('invoices')->where('id', $invoice->id)->update(['total' => 1])))->toThrow(QueryException::class, 'datos fiscales')
        ->and($attempt(fn () => DB::table('invoices')->where('id', $invoice->id)->delete()))->toThrow(QueryException::class, 'no se puede eliminar')
        ->and($attempt(fn () => DB::table('invoice_items')->where('invoice_id', $invoice->id)->update(['quantity' => 9])))->toThrow(QueryException::class, 'líneas')
        ->and($attempt(fn () => DB::table('companies')->where('id', $invoice->company_id)->delete()))->toThrow(QueryException::class);

    expect((float) DB::table('invoices')->where('id', $invoice->id)->value('total'))->toBe(118.0);
})->skip(fn () => DB::getDriverName() !== 'pgsql', 'Triggers only on PostgreSQL');

test('SUNAT tracking columns keep working after issue', function () {
    $invoice = issuedInvoice();

    $invoice->update(['sunat_status' => 'accepted', 'sunat_code' => '0', 'sunat_message' => 'OK', 'cdr_path' => 'r.zip', 'retry_count' => 2, 'next_retry_at' => null]);
    DB::table('invoices')->where('id', $invoice->id)->update(['deadline_alerted_at' => now()]);

    expect($invoice->fresh()->sunat_status)->toBe('accepted');
});
