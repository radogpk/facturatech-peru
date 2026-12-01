<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('authenticated user only sees records from their own company', function () {
    $companyA = Company::factory()->create(['ruc' => '20111111111']);
    $companyB = Company::factory()->create(['ruc' => '20222222222']);

    $userA = User::factory()->create(['company_id' => $companyA->id, 'role' => 'admin']);
    $userB = User::factory()->create(['company_id' => $companyB->id, 'role' => 'admin']);

    $this->actingAs($userA);
    Customer::create([
        'doc_type' => '6',
        'doc_number' => '20333333333',
        'name' => 'CLIENTE A SAC',
    ]);

    $this->actingAs($userB);
    Customer::create([
        'doc_type' => '6',
        'doc_number' => '20444444444',
        'name' => 'CLIENTE B SAC',
    ]);

    $this->actingAs($userA);
    $customersA = Customer::all();
    expect($customersA)->toHaveCount(1)
        ->and($customersA->first()->name)->toBe('CLIENTE A SAC');
});

test('company sunat_sol_pass_enc is encrypted at rest and decrypted on read', function () {
    $company = Company::factory()->create([
        'sunat_sol_pass_enc' => 'MiClaveSecreta123',
    ]);

    $raw = \Illuminate\Support\Facades\DB::table('companies')->where('id', $company->id)->value('sunat_sol_pass_enc');

    expect($raw)->not->toBe('MiClaveSecreta123')
        ->and($company->fresh()->sunat_sol_pass_enc)->toBe('MiClaveSecreta123');
});
