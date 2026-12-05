<?php

namespace App\Notifications;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/** Daily-ish digest: documents still not accepted by SUNAT whose legal sending window closes within 24 hours. */
class InvoicesNearDeadline extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param Collection<int, Invoice> $invoices */
    public function __construct(public Collection $invoices) {}

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = $this->invoices->count();

        $mail = (new MailMessage)
            ->subject($count === 1
                ? '1 comprobante vence su plazo SUNAT en menos de 24 horas'
                : "{$count} comprobantes vencen su plazo SUNAT en menos de 24 horas")
            ->greeting('Hola,')
            ->line('Estos comprobantes todavía no fueron aceptados por SUNAT y su plazo de envío está por vencer. Seguimos reintentando automáticamente, pero conviene revisarlos:');

        foreach ($this->invoices->take(20) as $invoice) {
            $mail->line("• {$invoice->series}-{$invoice->number} — S/ ".number_format((float) $invoice->total, 2)
                .' — vence '.$invoice->sunat_deadline_at?->timezone(config('app.timezone'))->format('d/m H:i')
                .($invoice->sunat_message ? " — {$invoice->sunat_message}" : ''));
        }

        if ($count > 20) {
            $mail->line('… y '.($count - 20).' más.');
        }

        return $mail->action('Ver comprobantes', url('/invoices'));
    }
}
