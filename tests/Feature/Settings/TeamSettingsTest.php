<?php

use App\Models\Company;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->admin = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
});

test('admin invites a cashier who receives a password link and joins the company', function () {
    $this->withoutVite();
    Notification::fake();

    $this->actingAs($this->admin)->post('/settings/team', [
        'name' => 'Cajera Uno',
        'email' => 'caja1@polleria.pe',
        'role' => 'cashier',
    ])->assertRedirect('/settings/team')->assertSessionHas('inviteLink');

    $cashier = User::where('email', 'caja1@polleria.pe')->sole();
    expect($cashier->company_id)->toBe($this->company->id)
        ->and($cashier->role)->toBe('cashier');
    Notification::assertSentTo($cashier, ResetPassword::class);
    expect(session('inviteLink.url'))->toContain('/reset-password/');

    $this->actingAs($this->admin)->get('/settings/team')
        ->assertInertia(fn (Assert $page) => $page->component('settings/Team')->has('members', 2));
});

test('invites reject emails that already have an account', function () {
    User::factory()->create(['email' => 'ocupado@example.com']);

    $this->actingAs($this->admin)->post('/settings/team', [
        'name' => 'X', 'email' => 'ocupado@example.com', 'role' => 'cashier',
    ])->assertSessionHasErrors('email');
});

test('admin changes roles and removes members but the company always keeps an admin', function () {
    $cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);

    $this->actingAs($this->admin)->patch("/settings/team/{$this->admin->id}", ['role' => 'cashier'])
        ->assertSessionHasErrors('member');
    $this->actingAs($this->admin)->delete("/settings/team/{$this->admin->id}")
        ->assertSessionHasErrors('member');

    $this->actingAs($this->admin)->patch("/settings/team/{$cashier->id}", ['role' => 'admin'])->assertRedirect();
    expect($cashier->fresh()->role)->toBe('admin');

    $this->actingAs($this->admin)->patch("/settings/team/{$this->admin->id}", ['role' => 'cashier'])->assertRedirect();
    expect($this->admin->fresh()->role)->toBe('cashier');

    $this->actingAs($cashier->fresh())->delete("/settings/team/{$this->admin->id}")->assertRedirect();
    expect(User::find($this->admin->id))->toBeNull();
});

test('cashiers and admins of other companies cannot manage the team', function () {
    $cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);
    $otherAdmin = User::factory()->create(['company_id' => Company::factory()->create()->id, 'role' => 'admin']);

    $this->actingAs($cashier)->get('/settings/team')->assertForbidden();
    $this->actingAs($cashier)->post('/settings/team', ['name' => 'X', 'email' => 'x@x.pe', 'role' => 'admin'])->assertForbidden();

    $this->actingAs($otherAdmin)->delete("/settings/team/{$cashier->id}")->assertNotFound();
    $this->actingAs($otherAdmin)->patch("/settings/team/{$cashier->id}", ['role' => 'admin'])->assertNotFound();
    expect($cashier->fresh())->not->toBeNull()->role->toBe('cashier');
});
