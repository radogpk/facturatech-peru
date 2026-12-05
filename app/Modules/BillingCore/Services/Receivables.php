<?php

namespace App\Modules\BillingCore\Services;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\ReceivablePayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What customers still owe on credit facturas. The debt is the installments printed on the document
 * (already net of detraction), minus credit notes, minus payments received; payments and credit notes
 * cover the earliest installment first.
 */
final class Receivables
{
    private const CENT = 0.005;

    /** Credit facturas of the company's current environment not yet marked as fully collected. */
    public static function openQuery(Company $company): Builder
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('sunat_env', $company->sunat_env)
            ->where('payment_method', 'credito')
            ->whereNull('settled_at')
            ->where('doc_type', '01')
            ->whereNotIn('sunat_status', CreditNoteBalance::VOID_STATUSES);
    }

    public static function isReceivable(Invoice $invoice): bool
    {
        return $invoice->doc_type === '01'
            && $invoice->payment_method === 'credito'
            && ! in_array($invoice->sunat_status, CreditNoteBalance::VOID_STATUSES, true);
    }

    /**
     * @return array{
     *     currency: string, due_total: float, credited: float, paid: float, outstanding: float, overdue: float,
     *     status: 'paid'|'overdue'|'pending', next_due_date: ?string, next_due_amount: float, days_to_next_due: ?int,
     *     installments: list<array{number: int, due_date: string, amount: float, pending: float, status: string}>,
     *     payments: list<array{id: int, amount: float, paid_at: string, method: string, reference: ?string}>
     * }
     */
    public static function state(Invoice $invoice): array
    {
        $invoice->loadMissing(['receivablePayments', 'creditNotes']);
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

        $installments = collect($invoice->installments ?? [])
            ->map(fn (array $row) => ['due_date' => (string) $row['due_date'], 'amount' => round((float) $row['amount'], 2)])
            ->sortBy('due_date')->values();
        $dueTotal = round($installments->sum('amount'), 2);
        $credited = round($invoice->creditNotes->whereNotIn('sunat_status', CreditNoteBalance::VOID_STATUSES)->sum(fn (Invoice $note) => (float) $note->total), 2);
        $paid = round($invoice->receivablePayments->sum(fn (ReceivablePayment $payment) => (float) $payment->amount), 2);

        $covered = $credited + $paid;
        $rows = [];
        $overdue = 0.0;
        $next = null;
        foreach ($installments as $index => $installment) {
            $applied = min($installment['amount'], max(0, $covered));
            $covered -= $applied;
            $pending = round($installment['amount'] - $applied, 2);
            $isOverdue = $pending > self::CENT && CarbonImmutable::parse($installment['due_date'])->lt($today);
            $status = $pending <= self::CENT ? 'paid' : ($isOverdue ? 'overdue' : ($applied > self::CENT ? 'partial' : 'pending'));

            if ($isOverdue) {
                $overdue += $pending;
            }
            if ($pending > self::CENT && $next === null) {
                $next = ['due_date' => $installment['due_date'], 'amount' => $pending];
            }
            $rows[] = ['number' => $index + 1, 'due_date' => $installment['due_date'], 'amount' => $installment['amount'], 'pending' => max(0, $pending), 'status' => $status];
        }

        $outstanding = round(max(0, $dueTotal - $credited - $paid), 2);

        return [
            'currency' => $invoice->currency,
            'due_total' => $dueTotal,
            'credited' => $credited,
            'paid' => $paid,
            'outstanding' => $outstanding,
            'overdue' => round($overdue, 2),
            'status' => $outstanding <= self::CENT ? 'paid' : ($overdue > self::CENT ? 'overdue' : 'pending'),
            'next_due_date' => $next['due_date'] ?? null,
            'next_due_amount' => round($next['amount'] ?? 0, 2),
            'days_to_next_due' => $next ? (int) $today->diffInDays(CarbonImmutable::parse($next['due_date']), false) : null,
            'installments' => $rows,
            'payments' => $invoice->receivablePayments->sortByDesc('paid_at')->values()->map(fn (ReceivablePayment $payment) => [
                'id' => $payment->id,
                'amount' => (float) $payment->amount,
                'paid_at' => $payment->paid_at->toDateString(),
                'method' => ReceivablePayment::METHODS[$payment->method] ?? $payment->method,
                'reference' => $payment->reference,
            ])->all(),
        ];
    }

    /** Never more than the balance: two people recording the same payment at once cannot both succeed. */
    public static function record(Invoice $invoice, float $amount, CarbonImmutable $paidAt, string $method, ?string $reference, ?User $by): ReceivablePayment
    {
        return DB::transaction(function () use ($invoice, $amount, $paidAt, $method, $reference, $by) {
            $invoice = Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $outstanding = self::state($invoice)['outstanding'];
            if ($amount > $outstanding + self::CENT) {
                throw ValidationException::withMessages(['amount' => 'El saldo pendiente es '.$invoice->money($outstanding).': no se puede cobrar más.']);
            }

            $payment = ReceivablePayment::create([
                'company_id' => $invoice->company_id,
                'invoice_id' => $invoice->id,
                'amount' => round($amount, 2),
                'paid_at' => $paidAt->toDateString(),
                'method' => $method,
                'reference' => $reference,
                'recorded_by' => $by?->id,
            ]);

            self::refreshSettled($invoice->unsetRelation('receivablePayments'));

            return $payment;
        });
    }

    public static function delete(ReceivablePayment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $invoice = Invoice::withoutGlobalScopes()->whereKey($payment->invoice_id)->lockForUpdate()->firstOrFail();
            $payment->delete();
            self::refreshSettled($invoice);
        });
    }

    /** Marks (or unmarks) the invoice as fully collected so it leaves (or returns to) the open list. */
    public static function refreshSettled(Invoice $invoice): void
    {
        $settled = self::state($invoice->unsetRelation('receivablePayments')->unsetRelation('creditNotes'))['status'] === 'paid';
        if ($settled === ($invoice->settled_at !== null)) {
            return;
        }

        Invoice::withoutGlobalScopes()->whereKey($invoice->id)->update(['settled_at' => $settled ? now() : null]);
        $invoice->settled_at = $settled ? now() : null;
    }
}
