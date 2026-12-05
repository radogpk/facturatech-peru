<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use App\Notifications\SubscriptionExpiring;
use App\Notifications\SubscriptionsDueDigest;
use App\Support\Subscription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

class RemindSubscriptionsCommand extends Command
{
    protected $signature = 'subscriptions:remind';

    protected $description = 'Avisa por correo a los comercios cuyo plan vence pronto o venció, y te manda la lista de cobros.';

    /** Days before the end (negative: after) on which the merchant gets an email. */
    public const MERCHANT_DAYS = [15, 3, 0, -1];

    public function handle(): int
    {
        $today = Subscription::today();
        $due = Company::query()
            ->where('is_active', true)
            ->whereNotNull('paid_until')
            ->where('paid_until', '<=', $today->addDays(Subscription::WARN_DAYS)->toDateString())
            ->where('paid_until', '>=', $today->subDays(30)->toDateString())
            ->orderBy('paid_until')
            ->get();

        $notified = 0;
        foreach ($due as $company) {
            $daysLeft = Subscription::state($company)['days_left'];
            // Once per company, period and day, even if the scheduler runs this twice.
            $key = "subscription-reminder:{$company->id}:{$company->paid_until->toDateString()}:{$daysLeft}";
            if (in_array($daysLeft, self::MERCHANT_DAYS, true) && Cache::add($key, true, now()->addDays(3))) {
                $admins = $company->admins()->get();
                if ($admins->isNotEmpty()) {
                    Notification::send($admins, new SubscriptionExpiring($company, $daysLeft));
                    $notified++;
                }
            }
        }

        $platformAdmins = User::where('is_platform_admin', true)->get();
        if ($due->isNotEmpty() && $platformAdmins->isNotEmpty() && Cache::add('subscription-digest:'.$today->toDateString(), true, now()->addDays(2))) {
            Notification::send($platformAdmins, new SubscriptionsDueDigest($due->map(fn (Company $company) => [
                'razon_social' => $company->razon_social,
                'paid_until' => $company->paid_until->format('d/m/Y'),
                'days_left' => Subscription::state($company)['days_left'],
                'plan_price' => $company->plan_price !== null ? (float) $company->plan_price : null,
            ])->values()->all()));
        }

        $this->info("Comercios por vencer o vencidos: {$due->count()}. Avisados hoy: {$notified}.");

        return self::SUCCESS;
    }
}
