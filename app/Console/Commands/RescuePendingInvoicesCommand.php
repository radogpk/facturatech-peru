<?php

namespace App\Console\Commands;

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Invoice;
use Illuminate\Console\Command;

class RescuePendingInvoicesCommand extends Command
{
    protected $signature = 'invoices:rescue-pending';

    protected $description = 'Reencola comprobantes pendientes de envío o rescate CDR cuyo backoff venció.';

    public function handle(): int
    {
        Invoice::withoutGlobalScopes()
            ->where('sunat_status', 'sending')
            ->where('updated_at', '<=', now()->subMinutes(15))
            ->update(['sunat_status' => 'pending_send', 'next_retry_at' => now()]);

        Invoice::withoutGlobalScopes()
            ->where('sunat_status', 'recovering_cdr')
            ->where('updated_at', '<=', now()->subMinutes(15))
            ->update(['sunat_status' => 'pending_cdr_recovery', 'next_retry_at' => now()]);

        $due = Invoice::withoutGlobalScopes()
            ->whereIn('sunat_status', ['pending_send', 'pending_cdr_recovery'])
            ->where('next_retry_at', '<=', now())
            ->pluck('id');

        foreach ($due as $id) {
            SendInvoiceToSunatJob::dispatch($id);
        }

        return self::SUCCESS;
    }
}
