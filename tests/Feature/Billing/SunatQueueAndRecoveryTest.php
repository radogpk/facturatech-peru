<?php

use App\Console\Commands\RescuePendingInvoicesCommand;
use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Modules\SunatGateway\Contracts\SunatGatewayInterface;
use App\Modules\SunatGateway\DTOs\SunatBuildResult;
use App\Modules\SunatGateway\DTOs\SunatSendResult;
use App\Modules\SunatGateway\Enums\SunatSendOutcome;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makePendingInvoice(Company $company, array $overrides = []): Invoice
{
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
    ]);

    $number = $overrides['number'] ?? 1;
    $xmlPath = "cpe/{$company->id}/2026/12/{$company->ruc}-01-F001-{$number}.xml";
    Storage::disk('local')->put($xmlPath, '<Invoice>xml</Invoice>');

    return Invoice::withoutGlobalScopes()->create(array_merge([
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'doc_type' => '01',
        'series' => 'F001',
        'number' => $number,
        'issue_date' => now()->toDateString(),
        'issued_at' => now(),
        'sunat_deadline_at' => now()->addDays(3),
        'subtotal' => 100,
        'igv' => 18,
        'total' => 118,
        'hash_cpe' => 'HASH',
        'qr_payload' => 'QR',
        'xml_path' => $xmlPath,
        'sunat_status' => 'pending_send',
        'retry_count' => 0,
        'next_retry_at' => now(),
        'public_token' => Str::random(48),
    ], $overrides));
}

test('transient failure schedules backoff retry and marks failed_permanent after deadline', function () {
    Storage::fake('local');
    $this->travelTo(now()->startOfSecond());

    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', 'SUNAT timeout');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            throw new LogicException('unused');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();
    expect($invoice->sunat_status)->toBe('pending_send')
        ->and($invoice->retry_count)->toBe(1)
        ->and($invoice->next_retry_at->equalTo(now()->addMinute()))->toBeTrue();

    // Verify full backoff schedule: 1m -> 5m -> 15m -> 1h -> 3h -> 6h (and capped at 6h)
    $expectedMinutes = [5, 15, 60, 180, 360, 360];
    foreach ($expectedMinutes as $minutes) {
        $invoice->update(['sunat_deadline_at' => now()->addDays(3)]);
        (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
        $invoice->refresh();
        expect($invoice->next_retry_at->equalTo(now()->addMinutes($minutes)))->toBeTrue();
    }

    $invoice->update(['sunat_deadline_at' => now()->subMinute()]);
    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    expect($invoice->fresh()->sunat_status)->toBe('failed_permanent')
        ->and($invoice->fresh()->next_retry_at)->toBeNull();
});

test('error 1033 switches to pending_cdr_recovery and recovers CDR without altering number', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface
    {
        public int $sendCalls = 0;

        public int $consultCalls = 0;

        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            $this->sendCalls++;

            return new SunatSendResult(SunatSendOutcome::AlreadyExists1033, '1033', 'Ya registrado');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            $this->consultCalls++;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'La Factura fue aceptada', 'ZIP_BYTES');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();

    expect($gateway->sendCalls)->toBe(1)
        ->and($gateway->consultCalls)->toBe(1)
        ->and($invoice->number)->toBe(1)
        ->and($invoice->sunat_status)->toBe('accepted')
        ->and($invoice->cdr_path)->not->toBeNull()
        ->and($invoice->next_retry_at)->toBeNull();
    Storage::disk('local')->assertExists($invoice->cdr_path);
});

test('pending_cdr_recovery stays in cdr recovery on transient consult failure and recovers later without re-sending xml', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company, [
        'sunat_status' => 'pending_cdr_recovery',
        'sunat_code' => '1033',
    ]);

    $failingGateway = new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            throw new LogicException('must not re-send XML during CDR recovery');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::TransientFailure, 'HTTP', 'Consult timeout');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($failingGateway);
    $invoice->refresh();
    expect($invoice->sunat_status)->toBe('pending_cdr_recovery')
        ->and($invoice->retry_count)->toBe(1)
        ->and($invoice->next_retry_at)->not->toBeNull();

    $okGateway = new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            throw new LogicException('must not re-send XML during CDR recovery');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::AcceptedWithObs, '0', 'Aceptado con observaciones', 'ZIP_OBS');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($okGateway);
    $invoice->refresh();
    expect($invoice->sunat_status)->toBe('accepted_with_obs')
        ->and($invoice->cdr_path)->not->toBeNull()
        ->and($invoice->next_retry_at)->toBeNull();
    Storage::disk('local')->assertExists($invoice->cdr_path);
});

test('definitive rejection stops retries immediately', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $invoice = makePendingInvoice($company);

    $gateway = new class implements SunatGatewayInterface
    {
        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            return new SunatSendResult(SunatSendOutcome::Rejected, '2017', 'RUC no habido');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            throw new LogicException('unused');
        }
    };

    (new SendInvoiceToSunatJob($invoice->id))->handle($gateway);
    $invoice->refresh();

    expect($invoice->sunat_status)->toBe('rejected')
        ->and($invoice->sunat_code)->toBe('2017')
        ->and($invoice->next_retry_at)->toBeNull();
});

test('job is idempotent when invoice is already sending or in a terminal state', function () {
    Storage::fake('local');
    $company = Company::factory()->create();
    $sending = makePendingInvoice($company, ['number' => 1, 'sunat_status' => 'sending']);
    $accepted = makePendingInvoice($company, ['number' => 2, 'sunat_status' => 'accepted']);

    $gateway = new class implements SunatGatewayInterface
    {
        public int $calls = 0;

        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            $this->calls++;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'OK');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            $this->calls++;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'OK');
        }
    };

    (new SendInvoiceToSunatJob($sending->id))->handle($gateway);
    (new SendInvoiceToSunatJob($accepted->id))->handle($gateway);

    expect($gateway->calls)->toBe(0);
});

test('rescue command requeues due pending_send and stuck sending invoices and is scheduled every 10 minutes', function () {
    Storage::fake('local');
    Queue::fake();
    $company = Company::factory()->create();

    $due = makePendingInvoice($company, [
        'number' => 1,
        'sunat_status' => 'pending_send',
        'next_retry_at' => now()->subMinute(),
    ]);
    $stuck = makePendingInvoice($company, [
        'number' => 2,
        'sunat_status' => 'sending',
    ]);
    DB::table('invoices')->where('id', $stuck->id)->update(['updated_at' => now()->subMinutes(20)]);

    $notDue = makePendingInvoice($company, [
        'number' => 3,
        'sunat_status' => 'pending_send',
        'next_retry_at' => now()->addMinutes(5),
    ]);

    $this->artisan('invoices:rescue-pending')->assertSuccessful();

    expect($stuck->fresh()->sunat_status)->toBe('pending_send');
    Queue::assertPushed(SendInvoiceToSunatJob::class, 2);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $due->id);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $stuck->id);
    Queue::assertNotPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $notDue->id);

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'invoices:rescue-pending'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('*/10 * * * *');
});

test('manual retry endpoint dispatches job for pending invoices and enforces tenant isolation', function () {
    Storage::fake('local');
    Queue::fake();

    $companyA = Company::factory()->create(['cdt_pem_path' => 'tenants/a/cert.pem']);
    $companyB = Company::factory()->create(['cdt_pem_path' => 'tenants/b/cert.pem']);
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);

    $pendingCdr = makePendingInvoice($companyA, [
        'number' => 10,
        'sunat_status' => 'pending_cdr_recovery',
        'next_retry_at' => now()->addHour(),
    ]);
    $rejected = makePendingInvoice($companyA, [
        'number' => 11,
        'sunat_status' => 'rejected',
        'next_retry_at' => null,
    ]);

    $this->actingAs($userB)->post("/invoices/{$pendingCdr->id}/retry")->assertNotFound();

    $this->actingAs($userA)->post("/invoices/{$pendingCdr->id}/retry")->assertRedirect();
    $this->actingAs($userA)->post("/invoices/{$rejected->id}/retry")->assertRedirect();

    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $pendingCdr->id);
});

test('job is idempotent when invoice is recovering_cdr and rescue command rescues stuck recovering_cdr rows', function () {
    Storage::fake('local');
    Queue::fake();
    $company = Company::factory()->create();

    $recovering = makePendingInvoice($company, [
        'number' => 20,
        'sunat_status' => 'recovering_cdr',
    ]);

    $gateway = new class implements SunatGatewayInterface
    {
        public int $calls = 0;

        public function buildAndSign(Company $c, array $p): SunatBuildResult
        {
            throw new LogicException('unused');
        }

        public function sendSignedXml(Company $c, string $name, string $xml): SunatSendResult
        {
            $this->calls++;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'OK');
        }

        public function consultCdr(Company $c, string $t, string $s, int $n): SunatSendResult
        {
            $this->calls++;

            return new SunatSendResult(SunatSendOutcome::Accepted, '0', 'OK');
        }
    };

    (new SendInvoiceToSunatJob($recovering->id))->handle($gateway);
    expect($gateway->calls)->toBe(0);

    $recentRecovering = makePendingInvoice($company, [
        'number' => 21,
        'sunat_status' => 'recovering_cdr',
    ]);

    DB::table('invoices')->where('id', $recovering->id)->update(['updated_at' => now()->subMinutes(20)]);

    $this->artisan('invoices:rescue-pending')->assertSuccessful();

    expect($recovering->fresh()->sunat_status)->toBe('pending_cdr_recovery')
        ->and($recentRecovering->fresh()->sunat_status)->toBe('recovering_cdr');

    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $recovering->id);
    Queue::assertNotPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $recentRecovering->id);
});

test('rescue requeues a due document once per grace window, on the sunat queue', function () {
    Storage::fake('local');
    Queue::fake();

    $invoice = makePendingInvoice(Company::factory()->create(), ['next_retry_at' => now()->subMinute()]);

    $this->artisan('invoices:rescue-pending')->assertSuccessful();
    Queue::assertPushedOn('sunat', SendInvoiceToSunatJob::class);
    expect($invoice->fresh()->next_retry_at->isFuture())->toBeTrue();

    // A SUNAT outage keeps the document pending: the next runs must not stack duplicate jobs.
    $this->travel(10)->minutes();
    $this->artisan('invoices:rescue-pending')->assertSuccessful();
    Queue::assertPushed(SendInvoiceToSunatJob::class, 1);

    $this->travel(RescuePendingInvoicesCommand::GRACE_MINUTES)->minutes();
    $this->artisan('invoices:rescue-pending')->assertSuccessful();
    Queue::assertPushed(SendInvoiceToSunatJob::class, 2);
});

test('rescue is bounded per run and takes the oldest documents first', function () {
    Storage::fake('local');
    Queue::fake();
    $company = Company::factory()->create();

    $newest = makePendingInvoice($company, ['number' => 1, 'next_retry_at' => now()->subMinute()]);
    $oldest = makePendingInvoice($company, ['number' => 2, 'next_retry_at' => now()->subHours(2)]);
    $middle = makePendingInvoice($company, ['number' => 3, 'next_retry_at' => now()->subHour()]);

    $this->artisan('invoices:rescue-pending', ['--limit' => 2])->assertSuccessful();

    Queue::assertPushed(SendInvoiceToSunatJob::class, 2);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $oldest->id);
    Queue::assertPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $middle->id);
    Queue::assertNotPushed(SendInvoiceToSunatJob::class, fn (SendInvoiceToSunatJob $job) => $job->invoiceId === $newest->id);
});

test('issuing a document sends it through the dedicated sunat queue', function () {
    expect((new SendInvoiceToSunatJob(1))->queue)->toBe(SendInvoiceToSunatJob::QUEUE)
        ->and(SendInvoiceToSunatJob::QUEUE)->toBe('sunat');
});
