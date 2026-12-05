<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\ReceivablePayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
    $this->company = Company::factory()->create(['cdt_pem_path' => 'tenants/x/cert.pem.enc', 'sunat_env' => 'prod']);
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    $this->cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);
    $this->customer = Customer::factory()->create(['company_id' => $this->company->id, 'name' => 'GRAFICA LIMA SAC', 'phone' => '987654321']);

    // S/ 1000 on credit: one installment already overdue, one in the future.
    $this->invoice = creditInvoice($this->company, $this->customer, 1, [
        ['amount' => 500, 'due_date' => $this->today->subDays(5)->toDateString()],
        ['amount' => 500, 'due_date' => $this->today->addDays(25)->toDateString()],
    ]);
});

function creditInvoice(Company $company, Customer $customer, int $number, array $installments, array $overrides = []): Invoice
{
    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '01', 'series' => 'F001', 'number' => $number,
        'issue_date' => now()->subDays(40)->toDateString(), 'issued_at' => now()->subDays(40), 'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 847.46, 'igv' => 152.54, 'total' => 1000, 'hash_cpe' => 'HASH', 'qr_payload' => 'QR', 'xml_path' => "x/{$company->id}/{$number}.xml",
        'sunat_status' => 'accepted', 'sunat_env' => 'prod', 'public_token' => Str::random(48),
        'payment_method' => 'credito', 'installments' => $installments,
    ], $overrides));
}

function collect_(object $test, array $data, ?User $as = null): TestResponse
{
    return $test->actingAs($as ?? $test->cashier)->post("/invoices/{$test->invoice->id}/payments", array_merge([
        'amount' => 100, 'paid_at' => $test->today->toDateString(), 'method' => 'transferencia', 'reference' => 'OP-1',
    ], $data));
}

test('the receivables page lists open credit sales with what is overdue', function () {
    creditInvoice($this->company, $this->customer, 2, [['amount' => 300, 'due_date' => $this->today->addDays(3)->toDateString()]]);
    creditInvoice($this->company, $this->customer, 3, [], ['payment_method' => 'contado']);
    creditInvoice($this->company, $this->customer, 4, [['amount' => 900, 'due_date' => $this->today->subDay()->toDateString()]], ['sunat_status' => 'rejected']);

    $this->actingAs($this->cashier)->get('/receivables')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Receivables/Index')
        ->has('rows', 2)
        ->where('rows.0.number', 1) // earliest next due date first
        ->where('rows.0.receivable.status', 'overdue')
        ->where('rows.0.receivable.overdue', 500)
        ->where('rows.0.receivable.outstanding', 1000)
        ->where('rows.1.receivable.days_to_next_due', 3)
        ->where('summary.0.outstanding', 1300)
        ->where('summary.0.due_week', 300)
        ->where('overdueCount', 1));

    $this->actingAs($this->cashier)->get('/receivables?filter=overdue')->assertInertia(fn (Assert $page) => $page->has('rows', 1)->where('filter', 'overdue'));
});

test('payments cover the earliest installment first and never exceed the balance', function () {
    collect_($this, ['amount' => 300])->assertSessionHasNoErrors();

    $this->actingAs($this->cashier)->get("/invoices/{$this->invoice->id}")->assertInertia(fn (Assert $page) => $page
        ->where('receivable.outstanding', 700)
        ->where('receivable.paid', 300)
        ->where('receivable.installments.0.status', 'overdue')
        ->where('receivable.installments.0.pending', 200)
        ->where('receivable.installments.1.status', 'pending')
        ->where('receivable.next_due_amount', 200));

    collect_($this, ['amount' => 700.01])->assertSessionHasErrors('amount');
    collect_($this, ['paid_at' => $this->today->addDay()->toDateString()])->assertSessionHasErrors('paid_at');
    collect_($this, ['paid_at' => $this->today->subDays(60)->toDateString()])->assertSessionHasErrors('paid_at');
    collect_($this, ['method' => 'bitcoin'])->assertSessionHasErrors('method');

    expect(ReceivablePayment::count())->toBe(1)
        ->and(AuditLog::where('action', 'invoice.payment_recorded')->where('company_id', $this->company->id)->exists())->toBeTrue();
});

test('paying the balance closes the sale, and cancelling a payment reopens it', function () {
    collect_($this, ['amount' => 1000])->assertSessionHasNoErrors()->assertSessionHas('success', 'Cobro registrado: la factura F001-1 quedó pagada.');

    expect($this->invoice->fresh()->settled_at)->not->toBeNull();
    $this->actingAs($this->cashier)->get('/receivables')->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    collect_($this, ['amount' => 1])->assertSessionHasErrors('amount');

    $payment = ReceivablePayment::first();
    $this->actingAs($this->cashier)->delete("/invoices/{$this->invoice->id}/payments/{$payment->id}")->assertForbidden();
    $this->actingAs($this->admin)->delete("/invoices/{$this->invoice->id}/payments/{$payment->id}")->assertRedirect();

    expect($this->invoice->fresh()->settled_at)->toBeNull()
        ->and(AuditLog::where('action', 'invoice.payment_deleted')->exists())->toBeTrue();
    $this->actingAs($this->cashier)->get('/receivables')->assertInertia(fn (Assert $page) => $page->has('rows', 1));
});

test('a credit note reduces what the customer owes', function () {
    Invoice::withoutGlobalScopes()->create([
        'company_id' => $this->company->id, 'customer_id' => $this->customer->id, 'doc_type' => '07', 'series' => 'FC01', 'number' => 1,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 847.46, 'igv' => 152.54, 'total' => 1000, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'nc.xml',
        'sunat_status' => 'accepted', 'sunat_env' => 'prod', 'public_token' => Str::random(48), 'related_invoice_id' => $this->invoice->id,
        'credit_note_reason_code' => '01', 'credit_note_reason_desc' => 'ANULACION DE LA OPERACION',
    ]);

    $this->actingAs($this->cashier)->get('/receivables')->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    expect($this->invoice->fresh()->settled_at)->not->toBeNull();
    $this->actingAs($this->cashier)->get("/invoices/{$this->invoice->id}")->assertInertia(fn (Assert $page) => $page
        ->where('receivable.status', 'paid')
        ->where('receivable.credited', 1000));
});

test('only credit facturas of the own company take payments', function () {
    // Created before anyone signs in: once signed in, new rows are tied to the user's own company.
    $other = Company::factory()->create(['sunat_env' => 'prod']);
    $foreign = creditInvoice($other, Customer::factory()->create(['company_id' => $other->id]), 1, [['amount' => 100, 'due_date' => $this->today->toDateString()]]);
    $cash = creditInvoice($this->company, $this->customer, 5, [], ['payment_method' => 'contado']);

    $this->actingAs($this->cashier)->post("/invoices/{$cash->id}/payments", ['amount' => 10, 'paid_at' => $this->today->toDateString(), 'method' => 'efectivo'])
        ->assertSessionHasErrors('amount');

    $this->actingAs($this->cashier)->post("/invoices/{$foreign->id}/payments", ['amount' => 10, 'paid_at' => $this->today->toDateString(), 'method' => 'efectivo'])
        ->assertNotFound();

    $this->actingAs($this->cashier)->get("/invoices/{$cash->id}")->assertInertia(fn (Assert $page) => $page->where('receivable', null));
    expect(ReceivablePayment::count())->toBe(0);
});
