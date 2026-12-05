<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Notifications\SubscriptionExpiring;
use App\Notifications\SubscriptionsDueDigest;
use App\Support\Subscription;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->operator = User::factory()->create(['company_id' => null, 'is_platform_admin' => true]);
    $this->company = Company::factory()->create(['razon_social' => 'IMPRESORAS INDUSTRIALES SAC']);
    $this->owner = User::factory()->create(['company_id' => $this->company->id, 'role' => 'admin']);
    $this->today = Subscription::today();
});

function pay(object $test, array $overrides = []): TestResponse
{
    return $test->actingAs($test->operator)->post("/platform/companies/{$test->company->id}/payments", array_merge([
        'amount' => 200, 'months' => 12, 'method' => 'yape', 'reference' => 'OP-123', 'paid_at' => $test->today->toDateString(),
    ], $overrides));
}

test('recording a payment sets the paid period and shows it on the panel', function () {
    pay($this)->assertSessionHasNoErrors()->assertRedirect();

    $expected = $this->today->addYear()->subDay()->toDateString();
    expect($this->company->fresh()->paid_until->toDateString())->toBe($expected)
        ->and((float) $this->company->fresh()->plan_price)->toBe(200.0)
        ->and(SubscriptionPayment::count())->toBe(1)
        ->and(AuditLog::where('action', 'company.payment_recorded')->where('company_id', $this->company->id)->exists())->toBeTrue();

    $this->actingAs($this->operator)->get('/platform')->assertInertia(fn (Assert $page) => $page
        ->where('companies.0.subscription.status', 'active')
        ->where('companies.0.subscription.paid_until', $expected)
        ->where('companies.0.subscription.payments.0.method', 'Yape')
        ->where('totals.year_revenue', 200));
});

test('paying early continues the current period and paying late starts on the payment date', function () {
    $this->company->forceFill(['paid_until' => $this->today->addDays(10)->toDateString()])->save();
    pay($this, ['months' => 1]);
    $payment = SubscriptionPayment::latest('id')->first();
    expect($payment->period_from->toDateString())->toBe($this->today->addDays(11)->toDateString())
        ->and($this->company->fresh()->paid_until->toDateString())->toBe($this->today->addDays(11)->addMonthNoOverflow()->subDay()->toDateString());

    $this->company->forceFill(['paid_until' => $this->today->subDays(20)->toDateString()])->save();
    pay($this, ['months' => 1, 'paid_at' => $this->today->subDays(2)->toDateString()]);
    expect(SubscriptionPayment::latest('id')->first()->period_from->toDateString())->toBe($this->today->subDays(2)->toDateString());
});

test('a payment recorded by mistake can be cancelled', function () {
    pay($this);
    $first = $this->company->fresh()->paid_until->toDateString();
    pay($this);
    $second = SubscriptionPayment::latest('id')->first();

    $this->actingAs($this->operator)->delete("/platform/companies/{$this->company->id}/payments/{$second->id}")->assertRedirect();

    expect($this->company->fresh()->paid_until->toDateString())->toBe($first)
        ->and(AuditLog::where('action', 'company.payment_deleted')->exists())->toBeTrue();
});

test('only the platform admin records payments, never in the future', function () {
    $this->actingAs($this->owner)->post("/platform/companies/{$this->company->id}/payments", ['amount' => 200, 'months' => 12, 'method' => 'yape', 'paid_at' => $this->today->toDateString()])
        ->assertForbidden();

    pay($this, ['paid_at' => $this->today->addDay()->toDateString()])->assertSessionHasErrors('paid_at');
    pay($this, ['months' => 7])->assertSessionHasErrors('months');
    expect(SubscriptionPayment::count())->toBe(0);
});

test('reminders go to the merchant on fixed days and to you as a daily list, once', function () {
    Notification::fake();
    $this->company->forceFill(['paid_until' => $this->today->addDays(3)->toDateString(), 'plan_price' => 200, 'billing_months' => 12])->save();

    $quiet = Company::factory()->create(['paid_until' => $this->today->addDays(7)->toDateString()]);
    $quietOwner = User::factory()->create(['company_id' => $quiet->id, 'role' => 'admin']);
    $expired = Company::factory()->create(['paid_until' => $this->today->subDay()->toDateString()]);
    $expiredOwner = User::factory()->create(['company_id' => $expired->id, 'role' => 'admin']);
    $suspended = Company::factory()->create(['paid_until' => $this->today->toDateString(), 'is_active' => false]);
    $suspendedOwner = User::factory()->create(['company_id' => $suspended->id, 'role' => 'admin']);

    $this->artisan('subscriptions:remind')->assertSuccessful();
    $this->artisan('subscriptions:remind')->assertSuccessful();

    Notification::assertSentToTimes($this->owner, SubscriptionExpiring::class, 1);
    Notification::assertSentTo($this->owner, SubscriptionExpiring::class, fn (SubscriptionExpiring $n) => $n->daysLeft === 3);
    Notification::assertSentToTimes($expiredOwner, SubscriptionExpiring::class, 1);
    Notification::assertNotSentTo($quietOwner, SubscriptionExpiring::class);
    Notification::assertNotSentTo($suspendedOwner, SubscriptionExpiring::class);

    Notification::assertSentToTimes($this->operator, SubscriptionsDueDigest::class, 1);
    Notification::assertSentTo($this->operator, SubscriptionsDueDigest::class, fn (SubscriptionsDueDigest $n) => count($n->companies) === 3);

    $mail = (new SubscriptionExpiring($this->company->fresh(), 3))->toMail($this->owner);
    expect($mail->subject)->toBe('Tu plan de facturación vence en 3 días');

    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);
    expect($commands->contains(fn (string $command) => str_contains($command, 'subscriptions:remind')))->toBeTrue();
});

test('the merchant admin sees a notice when the plan is about to end, the cashier does not', function () {
    $cashier = User::factory()->create(['company_id' => $this->company->id, 'role' => 'cashier']);

    $this->company->forceFill(['paid_until' => $this->today->addDays(30)->toDateString()])->save();
    $this->actingAs($this->owner->fresh())->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('subscriptionNotice', null));

    $this->company->forceFill(['paid_until' => $this->today->addDays(5)->toDateString()])->save();
    $this->actingAs($this->owner->fresh())->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('subscriptionNotice.status', 'due_soon')
        ->where('subscriptionNotice.days_left', 5));
    $this->actingAs($cashier)->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('subscriptionNotice', null));

    $this->company->forceFill(['paid_until' => $this->today->subDays(2)->toDateString()])->save();
    $this->actingAs($this->owner->fresh())->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('subscriptionNotice.status', 'expired'));
});
