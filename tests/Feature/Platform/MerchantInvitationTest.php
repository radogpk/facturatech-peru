<?php

use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

function platformOperator(): User
{
    $operator = User::factory()->create(['company_id' => null]);
    $operator->forceFill(['is_platform_admin' => true])->save();

    return $operator;
}

test('platform admin invites a merchant owner who gets a password link by email and on screen', function () {
    Notification::fake();
    $this->withoutVite();
    $operator = platformOperator();

    $this->actingAs($operator)
        ->post('/platform/invitations', ['name' => 'Rosa Quispe', 'email' => 'rosa@polleria.pe'])
        ->assertRedirect('/platform')
        ->assertSessionHas('inviteLink', fn (array $link) => $link['email'] === 'rosa@polleria.pe' && str_contains($link['url'], '/reset-password/'));

    $owner = User::where('email', 'rosa@polleria.pe')->firstOrFail();
    expect($owner->company_id)->toBeNull()
        ->and($owner->role)->toBe('admin')
        ->and($owner->is_platform_admin)->toBeFalse()
        ->and($owner->email_verified_at)->not->toBeNull();
    Notification::assertSentTo($owner, ResetPassword::class);

    $this->actingAs($operator)->get('/platform')
        ->assertInertia(fn (Assert $page) => $page
            ->has('pendingOwners', 1)
            ->where('pendingOwners.0.email', 'rosa@polleria.pe'));
});

test('invitation rejects an email that already has an account', function () {
    $operator = platformOperator();
    User::factory()->create(['email' => 'usado@correo.pe']);

    $this->actingAs($operator)
        ->post('/platform/invitations', ['name' => 'X', 'email' => 'usado@correo.pe'])
        ->assertSessionHasErrors('email');
});

test('pending invitations can be resent and cancelled, but users with a company or platform admins cannot be touched', function () {
    Notification::fake();
    $operator = platformOperator();
    $pending = User::factory()->create(['company_id' => null, 'role' => 'admin']);
    $company = Company::factory()->create();
    $merchant = User::factory()->create(['company_id' => $company->id]);

    $this->actingAs($operator)->post("/platform/invitations/{$pending->id}/resend")
        ->assertSessionHas('inviteLink', fn (array $link) => $link['email'] === $pending->email);
    Notification::assertSentTo($pending, ResetPassword::class);

    $this->actingAs($operator)->post("/platform/invitations/{$merchant->id}/resend")->assertNotFound();
    $this->actingAs($operator)->delete("/platform/invitations/{$merchant->id}")->assertNotFound();
    $this->actingAs($operator)->delete("/platform/invitations/{$operator->id}")->assertNotFound();

    $this->actingAs($operator)->delete("/platform/invitations/{$pending->id}")->assertRedirect('/platform');
    expect(User::find($pending->id))->toBeNull()
        ->and(User::find($merchant->id))->not->toBeNull();
});

test('only platform admins can invite merchants', function () {
    $company = Company::factory()->create();
    $tenantAdmin = User::factory()->create(['company_id' => $company->id, 'role' => 'admin']);
    $pending = User::factory()->create(['company_id' => null]);

    $this->actingAs($tenantAdmin)->post('/platform/invitations', ['name' => 'X', 'email' => 'x@correo.pe'])->assertForbidden();
    $this->actingAs($tenantAdmin)->delete("/platform/invitations/{$pending->id}")->assertForbidden();
    expect(User::where('email', 'x@correo.pe')->exists())->toBeFalse();
});

test('dashboard guides a new owner through setup until the company issues in production', function () {
    $this->withoutVite();
    $owner = User::factory()->create(['company_id' => null, 'role' => 'admin']);

    $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('setup.0', ['key' => 'company', 'done' => false])
        ->where('setup.1.done', false));

    $company = Company::factory()->create(['sunat_env' => 'beta', 'cdt_pem_path' => 'tenants/x/cert.pem.enc', 'sunat_sol_user' => 'MODDATOS']);
    $owner->forceFill(['company_id' => $company->id])->save();
    $owner = $owner->fresh();
    $cashier = User::factory()->create(['company_id' => $company->id, 'role' => 'cashier']);

    $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('setup.0.done', true)
        ->where('setup.1.done', true)
        ->where('setup.2', ['key' => 'test_invoice', 'done' => false])
        ->where('setup.3.done', false));

    $this->actingAs($cashier)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('setup', null));

    $customer = Customer::withoutGlobalScopes()->create(['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000', 'name' => 'CLIENTES VARIOS']);
    Invoice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'customer_id' => $customer->id, 'doc_type' => '03', 'series' => 'B001', 'number' => 1,
        'issue_date' => now()->toDateString(), 'issued_at' => now(), 'sunat_deadline_at' => now()->addDays(7),
        'subtotal' => 100, 'igv' => 18, 'total' => 118, 'hash_cpe' => 'H', 'qr_payload' => 'Q', 'xml_path' => 'x.xml',
        'sunat_status' => 'accepted', 'public_token' => 'tok-setup',
    ]);

    $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('setup.2.done', true));

    $company->forceFill(['sunat_env' => 'prod'])->save();
    $owner = $owner->fresh();
    $this->actingAs($owner)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('setup', null));
});
