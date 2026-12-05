<?php

namespace App\Notifications;

use App\Models\Company;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** To the merchant's admins: their paid period ends soon or just ended. */
class SubscriptionExpiring extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Company $company, public int $daysLeft) {}

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $until = $this->company->paid_until?->format('d/m/Y');
        $subject = match (true) {
            $this->daysLeft < 0 => "Tu plan de facturación venció el {$until}",
            $this->daysLeft === 0 => 'Tu plan de facturación vence hoy',
            default => "Tu plan de facturación vence en {$this->daysLeft} días",
        };

        return (new MailMessage)
            ->subject($subject)
            ->greeting('Hola,')
            ->line("El plan de facturación electrónica de {$this->company->razon_social} está pagado hasta el {$until}.")
            ->line($this->daysLeft < 0
                ? 'Renuévalo para seguir emitiendo. Los comprobantes que ya emitiste se siguen enviando a SUNAT.'
                : 'Renuévalo antes de esa fecha para seguir emitiendo sin interrupciones.')
            ->when($this->company->plan_price !== null, fn (MailMessage $mail) => $mail->line('Monto de tu plan: S/ '.number_format((float) $this->company->plan_price, 2).($this->company->billing_months ? " por {$this->company->billing_months} ".($this->company->billing_months === 1 ? 'mes' : 'meses') : '').'.'))
            ->line('Para renovar, responde este correo o escribe a tu proveedor.');
    }
}
