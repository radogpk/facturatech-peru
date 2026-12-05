<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Support\DatabaseBackup;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function seedBusinessData(): array
{
    $company = Company::factory()->create(['razon_social' => 'POLLERIA RESPALDO SAC', 'sunat_sol_pass_enc' => 'clave-sol']);
    $user = User::factory()->create(['company_id' => $company->id, 'email' => 'dueno@respaldo.pe']);
    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'doc_type' => '1', 'doc_number' => '45678912', 'name' => 'ANA TORRES']);
    $boleta = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => 1,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(5),
        'subtotal' => 42.37, 'igv' => 7.63, 'total' => 50, 'hash_cpe' => 'HASH1', 'qr_payload' => 'QR', 'xml_path' => 'a.xml',
        'sunat_status' => 'accepted', 'public_token' => Str::random(48),
    ]);
    $line = $boleta->items()->create([
        'unit_code' => 'NIU', 'description' => 'Pollo', 'quantity' => 2, 'unit_value' => 21.19, 'unit_price' => 25, 'igv_type' => '10', 'igv_amount' => 3.81, 'line_total' => 50,
    ]);
    $note = Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '07', 'series' => 'BC01', 'number' => 1,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(5),
        'subtotal' => 21.19, 'igv' => 3.81, 'total' => 25, 'hash_cpe' => 'HASH2', 'qr_payload' => 'QR', 'xml_path' => 'b.xml',
        'sunat_status' => 'accepted', 'public_token' => Str::random(48), 'related_invoice_id' => $boleta->id,
        'credit_note_reason_code' => '07', 'credit_note_reason_desc' => 'DEVOLUCION',
    ]);
    $note->items()->create([
        'unit_code' => 'NIU', 'description' => 'Pollo', 'quantity' => 1, 'unit_value' => 21.19, 'unit_price' => 25, 'igv_type' => '10', 'igv_amount' => 3.81, 'line_total' => 25, 'source_item_id' => $line->id,
    ]);
    AuditLog::record('invoice.issued', 'Emitió la boleta B001-1', $boleta, [], $company->id);

    return [$company, $user, $boleta, $note];
}

function businessRowCounts(): array
{
    return collect(DatabaseBackup::tablesInDependencyOrder())->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all();
}

test('a backup restores every business row into an empty database, with working sequences', function () {
    Storage::fake('local');
    [$company, $user, $boleta, $note] = seedBusinessData();
    $before = businessRowCounts();

    $backup = DatabaseBackup::create();

    expect($backup['path'])->toStartWith('backups/facturatech-')
        ->and(Storage::disk('local')->get($backup['path']))->not->toContain('POLLERIA')  // encrypted at rest
        ->and(Cache::get(DatabaseBackup::LAST_BACKUP_CACHE_KEY)['path'])->toBe($backup['path']);

    // Simulate losing the database. TRUNCATE skips the row triggers that protect issued documents.
    DB::statement('TRUNCATE '.collect(DatabaseBackup::tablesInDependencyOrder())->map(fn ($t) => "\"{$t}\"")->implode(', ').' RESTART IDENTITY CASCADE');
    expect(Invoice::withoutGlobalScopes()->count())->toBe(0);

    $result = DatabaseBackup::restore($backup['path']);

    expect(businessRowCounts())->toBe($before)
        ->and($result['rows'])->toBe(array_sum($before));

    $restoredNote = Invoice::withoutGlobalScopes()->find($note->id);
    expect($restoredNote->related_invoice_id)->toBe($boleta->id)
        ->and((float) $restoredNote->total)->toBe(25.0)
        ->and(Company::find($company->id)->sunat_sol_pass_enc)->toBe('clave-sol')
        ->and(User::find($user->id)->email)->toBe('dueno@respaldo.pe');

    // New rows continue after the restored ids instead of colliding with them.
    expect(Company::factory()->create()->id)->toBeGreaterThan($company->id);
});

test('restore refuses to run over existing data', function () {
    Storage::fake('local');
    seedBusinessData();
    $backup = DatabaseBackup::create();

    expect(fn () => DatabaseBackup::restore($backup['path']))->toThrow(RuntimeException::class, 'ya tiene datos');
});

test('pruning keeps the most recent backups and deletes the old ones', function () {
    Storage::fake('local');
    $this->travelTo(now()->setTime(12, 0));
    $disk = Storage::disk('local');
    foreach (range(0, 39) as $daysAgo) {
        $disk->put('backups/facturatech-'.now()->subDays($daysAgo)->format('Ymd').'-031500.json.gz.enc', 'x');
    }

    $deleted = DatabaseBackup::prune(days: 30, keep: 7);

    // Daily files at 03:15 from today back to 39 days ago: the 30-day cutoff (noon) removes days 30 to 39.
    expect($deleted)->toHaveCount(10)
        ->and(DatabaseBackup::list())->toHaveCount(30)
        ->and(DatabaseBackup::list()[0])->toContain(now()->format('Ymd'));
});

test('backup command reports the file and is scheduled daily', function () {
    Storage::fake('local');
    seedBusinessData();

    $this->artisan('backup:run')->expectsOutputToContain('Respaldo creado: backups/facturatech-')->assertSuccessful();

    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);
    expect($commands->contains(fn (string $command) => str_contains($command, 'backup:run')))->toBeTrue();
});
