<?php

namespace App\Support;

use App\Models\Company;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The merchant's paid period. Informative only: an overdue merchant is warned, never blocked automatically;
 * suspending stays a decision of the platform admin (and issued documents keep reaching SUNAT anyway).
 */
final class Subscription
{
    /** The merchant and the platform admin start being warned this many days before the end. */
    public const WARN_DAYS = 15;

    public const MONTH_OPTIONS = [1, 3, 6, 12, 24];

    /** @return array{status: 'none'|'active'|'due_soon'|'expired', paid_until: ?string, days_left: ?int} */
    public static function state(Company $company): array
    {
        if ($company->paid_until === null) {
            return ['status' => 'none', 'paid_until' => null, 'days_left' => null];
        }

        $daysLeft = (int) self::today()->diffInDays(CarbonImmutable::parse($company->paid_until), false);

        return [
            'status' => match (true) {
                $daysLeft < 0 => 'expired',
                $daysLeft <= self::WARN_DAYS => 'due_soon',
                default => 'active',
            },
            'paid_until' => CarbonImmutable::parse($company->paid_until)->toDateString(),
            'days_left' => $daysLeft,
        ];
    }

    /**
     * Renewing before the end continues the current period, so paying early loses no days; after it
     * expired, the new period starts on the payment date.
     */
    public static function recordPayment(Company $company, float $amount, int $months, string $method, ?string $reference, CarbonImmutable $paidAt, ?User $by): SubscriptionPayment
    {
        return DB::transaction(function () use ($company, $amount, $months, $method, $reference, $paidAt, $by) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $current = $company->paid_until ? CarbonImmutable::parse($company->paid_until) : null;
            $from = $current && $current->gte($paidAt) ? $current->addDay() : $paidAt;
            $to = $from->addMonthsNoOverflow($months)->subDay();

            $payment = SubscriptionPayment::create([
                'company_id' => $company->id,
                'amount' => $amount,
                'paid_at' => $paidAt->toDateString(),
                'period_from' => $from->toDateString(),
                'period_to' => $to->toDateString(),
                'months' => $months,
                'method' => $method,
                'reference' => $reference,
                'recorded_by' => $by?->id,
            ]);

            $company->forceFill(['paid_until' => $to->toDateString(), 'plan_price' => $amount, 'billing_months' => $months])->save();

            return $payment;
        });
    }

    /** Undo a payment recorded by mistake: the paid period goes back to what the other payments cover. */
    public static function deletePayment(SubscriptionPayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $company = Company::whereKey($payment->company_id)->lockForUpdate()->firstOrFail();
            $payment->delete();

            $latest = SubscriptionPayment::where('company_id', $company->id)->orderByDesc('period_to')->first();
            $company->forceFill([
                'paid_until' => $latest?->period_to?->toDateString(),
                'plan_price' => $latest?->amount,
                'billing_months' => $latest?->months,
            ])->save();
        });
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('app.timezone'))->startOfDay();
    }
}
