<?php

use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

test('demo seeder builds a ready-to-issue beta merchant with documents and can run twice', function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake(config('filesystems.default'));

    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $company = Company::where('ruc', '20000000001')->sole();
    expect($company->isReadyToIssue())->toBeTrue()
        ->and($company->sunat_env)->toBe('beta')
        ->and(Invoice::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(3)
        ->and(User::where('email', 'plataforma@demo.test')->sole()->is_platform_admin)->toBeTrue()
        ->and(User::where('email', 'caja@demo.test')->sole()->role)->toBe('cashier')
        ->and(User::where('email', 'nuevo@demo.test')->sole()->company_id)->toBeNull();
});

test('demo seeder refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new DemoSeeder)->setContainer(app())->__invoke())->toThrow(RuntimeException::class, 'no se ejecuta en producción');
    expect(User::where('email', 'plataforma@demo.test')->exists())->toBeFalse();
});
