<?php

namespace App\Notifications;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to company admins when SUNAT rejects a document or its legal sending window closed without success. */
class InvoiceNeedsAttention extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Invoice $invoice) {}

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->invoice;
        $number = "{$invoice->series}-{$invoice->number}";
        $rejected = $invoice->sunat_status === 'rejected';

        $mail = (new MailMessage)
            ->error()
            ->subject($rejected
                ? "SUNAT rechazó el comprobante {$number}"
                : "El comprobante {$number} no llegó a SUNAT dentro del plazo")
            ->greeting('Hola,')
            ->line($rejected
                ? "SUNAT rechazó el comprobante {$number} por S/ ".number_format((float) $invoice->total, 2).'.'
                : "No pudimos enviar el comprobante {$number} por S/ ".number_format((float) $invoice->total, 2).' antes de que venciera el plazo de SUNAT.');

        if ($invoice->sunat_message) {
            $mail->line('Respuesta de SUNAT: '.($invoice->sunat_code ? "[{$invoice->sunat_code}] " : '').$invoice->sunat_message);
        }

        return $mail
            ->line($rejected
                ? 'El comprobante no es válido. Corrige los datos y emite uno nuevo para tu cliente.'
                : 'Revisa el caso con tu contador: puede requerir regularización ante SUNAT.')
            ->action('Ver comprobante', url("/invoices/{$invoice->id}"));
    }
}
