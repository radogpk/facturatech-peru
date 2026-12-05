<?php

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use App\Notifications\InvoiceNeedsAttention;
use App\Notifications\InvoicesNearDeadline;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

function alertInvoice(Company $company, array $attributes = []): Invoice
{
    static $number = 0;
    $number++;
    $customer = Customer::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000'],
        ['name' => 'CLIENTES VARIOS'],
    );

    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => $number,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'cpe/x.xml',
        'sunat_status' => 'pending_send', 'public_token' => 'alert'.$number.uniqid(),
    ], $attributes));
}

function fakeGatewayReturning(SunatSendOutcome $outcome): void
{
    app()->instance(SunatGatewayInterface::class, new class($outcome) implements SunatGatewayInterface
    {
        public function __construct(private SunatSendOutcome $outcome) {}

        public function buildAndSign(Company $company, array $payload): SunatBuildResult
        {
            return new SunatBuildResult('<x/>', 'H', 'Q');
        }

        public function sendSignedXml(Company $company, string $xmlFileNameWithoutExt, string $xmlContent): SunatSendResult
        {
            return new SunatSendResult($this->outcome, $this->outcome === SunatSendOutcome::Rejected ? '2017' : 'HTTP', 'El RUC del receptor no existe');
        }

        public function consultCdr(Company $company, string $docType, string $series, int $number): SunatSendResult
        {
            return new SunatSendResult($this->outcome, '0', 'x');
        }
    });
}

test('company admins are emailed when SUNAT rejects a document, cashiers are not', function () {
    Notification::fake();
    Storage::fake('local');
    Storage::disk('local')->put('cpe/x.xml', '<x/>');
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);
    $invoice = alertInvoice($company);

    fakeGatewayReturning(SunatSendOutcome::Rejected);
    (new SendInvoiceToSunatJob($invoice->id))->handle(app(SunatGatewayInterface::class));

    Notification::assertSentTo($admin, InvoiceNeedsAttention::class, function ($notification) use ($invoice, $admin) {
        $mail = $notification->toMail($admin);

        return $notification->invoice->is($invoice)
            && str_contains($mail->subject, 'SUNAT rechazó')
            && str_contains(implode(' ', $mail->introLines), 'El RUC del receptor no existe');
    });
    Notification::assertNotSentTo($cashier, InvoiceNeedsAttention::class);
});

test('accepted documents and transient failures within the deadline send no email', function () {
    Notification::fake();
    Storage::fake('local');
    Storage::disk('local')->put('cpe/x.xml', '<x/>');
    $company = Company::factory()->create();
    User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);

    fakeGatewayReturning(SunatSendOutcome::Accepted);
    (new SendInvoiceToSunatJob(alertInvoice($company)->id))->handle(app(SunatGatewayInterface::class));

    fakeGatewayReturning(SunatSendOutcome::TransientFailure);
    (new SendInvoiceToSunatJob(alertInvoice($company)->id))->handle(app(SunatGatewayInterface::class));

    Notification::assertNothingSent();
});

test('a document whose deadline passes while failing alerts the admins as failed', function () {
    Notification::fake();
    Storage::fake('local');
    Storage::disk('local')->put('cpe/x.xml', '<x/>');
    $company = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $invoice = alertInvoice($company, ['sunat_deadline_at' => now()->subMinute()]);

    fakeGatewayReturning(SunatSendOutcome::TransientFailure);
    (new SendInvoiceToSunatJob($invoice->id))->handle(app(SunatGatewayInterface::class));

    expect($invoice->fresh()->sunat_status)->toBe('failed_permanent');
    Notification::assertSentTo($admin, InvoiceNeedsAttention::class,
        fn ($n) => str_contains($n->toMail($admin)->subject, 'dentro del plazo'));
});

test('deadline digest groups pending documents per company and alerts each document only once', function () {
    Notification::fake();
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $adminA = User::factory()->create(['company_id' => $companyA->id, 'role' => 'admin']);
    $adminB = User::factory()->create(['company_id' => $companyB->id, 'role' => 'admin']);

    $dueA1 = alertInvoice($companyA, ['sunat_deadline_at' => now()->addHours(3)]);
    $dueA2 = alertInvoice($companyA, ['sunat_status' => 'pending_cdr_recovery', 'sunat_deadline_at' => now()->addHours(20)]);
    alertInvoice($companyA, ['sunat_deadline_at' => now()->addDays(3)]);
    alertInvoice($companyA, ['sunat_status' => 'accepted', 'sunat_deadline_at' => now()->addHours(2)]);
    alertInvoice($companyB, ['sunat_deadline_at' => now()->addDays(2)]);

    $this->artisan('invoices:alert-deadlines')->assertSuccessful();

    Notification::assertSentTo($adminA, InvoicesNearDeadline::class, function ($notification) use ($dueA1, $dueA2) {
        return $notification->invoices->pluck('id')->sort()->values()->all() === collect([$dueA1->id, $dueA2->id])->sort()->values()->all();
    });
    Notification::assertNotSentTo($adminB, InvoicesNearDeadline::class);
    expect($dueA1->fresh()->deadline_alerted_at)->not->toBeNull();

    $this->artisan('invoices:alert-deadlines')->assertSuccessful();
    Notification::assertSentToTimes($adminA, InvoicesNearDeadline::class, 1);
});

test('deadline alert command is scheduled hourly', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command ?? '', 'invoices:alert-deadlines'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *');
});
