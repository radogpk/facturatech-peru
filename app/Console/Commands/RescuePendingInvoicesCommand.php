<?php

namespace App\Console\Commands;

use App\Jobs\SendInvoiceToSunatJob;
use App\Models\Invoice;
use Illuminate\Console\Command;

class RescuePendingInvoicesCommand extends Command
{
    protected $signature = 'invoices:rescue-pending {--limit=2000 : Máximo de comprobantes a reencolar en esta ejecución}';

    protected $description = 'Reencola comprobantes pendientes de envío o rescate CDR cuyo backoff venció.';

    /**
     * A requeued document is not considered again for this long: its job is already waiting in the queue,
     * and the job itself schedules the next retry if SUNAT fails. Without it, every run during a SUNAT
     * outage would push the same documents again and the queue would grow by thousands of duplicates.
     */
    public const GRACE_MINUTES = 15;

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

        // Oldest first, bounded: the next run picks up the rest, so one run never floods the queue.
        $due = Invoice::withoutGlobalScopes()
            ->whereIn('sunat_status', ['pending_send', 'pending_cdr_recovery'])
            ->where('next_retry_at', '<=', now())
            ->orderBy('next_retry_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        foreach ($due->chunk(500) as $ids) {
            Invoice::withoutGlobalScopes()->whereIn('id', $ids)->update(['next_retry_at' => now()->addMinutes(self::GRACE_MINUTES)]);
            foreach ($ids as $id) {
                SendInvoiceToSunatJob::dispatch($id);
            }
        }

        if ($due->isNotEmpty()) {
            $this->info("Reencolados: {$due->count()}.");
        }

        return self::SUCCESS;
    }
}
