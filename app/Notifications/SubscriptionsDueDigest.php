<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the platform admin: which merchants to collect from. */
class SubscriptionsDueDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param list<array{razon_social: string, paid_until: string, days_left: int, plan_price: ?float}> $companies */
    public function __construct(public array $companies) {}

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(count($this->companies) === 1 ? '1 comercio por cobrar' : count($this->companies).' comercios por cobrar')
            ->greeting('Hola,')
            ->line('Estos comercios tienen su plan por vencer o vencido:');

        foreach ($this->companies as $company) {
            $when = match (true) {
                $company['days_left'] < 0 => 'venció hace '.abs($company['days_left']).' día(s)',
                $company['days_left'] === 0 => 'vence hoy',
                default => "vence en {$company['days_left']} día(s)",
            };
            $price = $company['plan_price'] !== null ? ' — S/ '.number_format($company['plan_price'], 2) : '';
            $mail->line("• {$company['razon_social']}: {$when} ({$company['paid_until']}){$price}");
        }

        return $mail->action('Registrar pagos', url('/platform'));
    }
}
