<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Invoice;
use App\Notifications\InvoicesNearDeadline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

class AlertDeadlinesCommand extends Command
{
    protected $signature = 'invoices:alert-deadlines';

    protected $description = 'Avisa por correo a los administradores de cada empresa sobre comprobantes que vencen su plazo SUNAT en menos de 24 horas.';

    public function handle(): int
    {
        $dueSoon = Invoice::withoutGlobalScopes()
            ->whereIn('sunat_status', ['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'])
            ->whereNull('deadline_alerted_at')
            ->where('sunat_deadline_at', '>', now())
            ->where('sunat_deadline_at', '<=', now()->addDay())
            ->orderBy('sunat_deadline_at')
            ->get()
            ->groupBy('company_id');

        foreach ($dueSoon as $companyId => $invoices) {
            $admins = Company::find($companyId)?->admins()->get() ?? collect();
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new InvoicesNearDeadline($invoices->values()));
            }

            Invoice::withoutGlobalScopes()
                ->whereIn('id', $invoices->pluck('id'))
                ->update(['deadline_alerted_at' => now()]);
        }

        $this->info('Empresas avisadas: '.$dueSoon->count());

        return self::SUCCESS;
    }
}
