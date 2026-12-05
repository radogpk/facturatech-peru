<?php

namespace App\Notifications;

use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The customer's copy, emailed once SUNAT accepted the document. Links instead of attachments: the public
 * page always shows the current SUNAT status and lets them download the PDF, XML and CDR.
 */
class InvoiceSentToCustomer extends Notification implements ShouldQueue
{
    use Queueable;

    private const LABELS = ['01' => 'Factura', '03' => 'Boleta de venta', '07' => 'Nota de crédito'];

    public function __construct(public Invoice $invoice) {}

    /** @return string[] */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->invoice->loadMissing('company');
        $company = $invoice->company->nombre_comercial ?: $invoice->company->razon_social;
        $label = self::LABELS[$invoice->doc_type] ?? 'Comprobante';
        $number = "{$invoice->series}-".str_pad((string) $invoice->number, 8, '0', STR_PAD_LEFT);

        return (new MailMessage)
            ->subject("{$label} electrónica {$number} de {$company}")
            ->greeting('Hola,')
            ->line("{$company} (RUC {$invoice->company->ruc}) te emitió la {$label} electrónica {$number} por S/ ".number_format((float) $invoice->total, 2).'.')
            ->line('SUNAT ya la validó. Puedes verla, descargarla o imprimirla cuando quieras:')
            ->action('Ver comprobante', route('public.invoices.show', $invoice->public_token))
            ->line('PDF: '.route('public.invoices.pdf', $invoice->public_token))
            ->salutation("Gracias por tu compra.\n{$company}");
    }
}
