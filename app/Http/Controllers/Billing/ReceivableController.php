<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\ReceivablePayment;
use App\Modules\BillingCore\Services\Receivables;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** "Por cobrar": credit sales still owed by customers, and the payments received for them. */
class ReceivableController extends Controller
{
    public function index(Request $request): Response
    {
        $company = $request->user()->company;
        $filter = $request->string('filter')->toString() === 'overdue' ? 'overdue' : 'all';

        $rows = Receivables::openQuery($company)
            ->with(['customer:id,name,doc_number,phone', 'receivablePayments', 'creditNotes'])
            ->get()
            ->map(function (Invoice $invoice) {
                $state = Receivables::state($invoice);
                if ($state['status'] === 'paid') {
                    // Settled by a credit note issued after the last payment: take it off the open list.
                    Receivables::refreshSettled($invoice);

                    return null;
                }

                return [
                    'id' => $invoice->id,
                    'series' => $invoice->series,
                    'number' => $invoice->number,
                    'issue_date' => $invoice->issue_date?->toDateString(),
                    'currency' => $invoice->currency,
                    'total' => (float) $invoice->total,
                    'public_token' => $invoice->public_token,
                    'customer' => $invoice->customer?->only(['name', 'doc_number', 'phone']),
                    'receivable' => $state,
                ];
            })
            ->filter()
            ->sortBy(fn (array $row) => $row['receivable']['next_due_date'] ?? '9999-12-31')
            ->values();

        $summary = $rows->groupBy('currency')->map(fn ($group, $currency) => [
            'currency' => $currency,
            'outstanding' => round($group->sum('receivable.outstanding'), 2),
            'overdue' => round($group->sum('receivable.overdue'), 2),
            'due_week' => round($group->filter(fn ($row) => ($row['receivable']['days_to_next_due'] ?? 99) >= 0 && $row['receivable']['days_to_next_due'] <= 7)->sum('receivable.next_due_amount'), 2),
            'count' => $group->count(),
        ])->values();

        $collectedThisMonth = ReceivablePayment::query()
            ->join('invoices', 'invoices.id', '=', 'receivable_payments.invoice_id')
            ->where('invoices.sunat_env', $company->sunat_env)
            ->where('receivable_payments.paid_at', '>=', now()->startOfMonth()->toDateString())
            ->groupBy('invoices.currency')
            ->selectRaw('invoices.currency, SUM(receivable_payments.amount) AS total')
            ->pluck('total', 'currency')
            ->map(fn ($total) => round((float) $total, 2));

        return Inertia::render('Receivables/Index', [
            'rows' => $filter === 'overdue' ? $rows->where('receivable.status', 'overdue')->values() : $rows,
            'summary' => $summary,
            'collectedThisMonth' => $collectedThisMonth,
            'filter' => $filter,
            'paymentMethods' => ReceivablePayment::METHODS,
            'overdueCount' => $rows->where('receivable.status', 'overdue')->count(),
        ]);
    }

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        if (! Receivables::isReceivable($invoice)) {
            throw ValidationException::withMessages(['amount' => 'Solo se registran cobros de facturas al crédito.']);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'paid_at' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$invoice->issue_date->toDateString(), 'before_or_equal:'.CarbonImmutable::now(config('app.timezone'))->toDateString()],
            'method' => ['required', Rule::in(array_keys(ReceivablePayment::METHODS))],
            'reference' => ['nullable', 'string', 'max:100'],
        ], [
            'paid_at.after_or_equal' => 'La fecha del cobro no puede ser anterior a la emisión de la factura.',
            'paid_at.before_or_equal' => 'La fecha del cobro no puede ser futura.',
        ]);

        $payment = Receivables::record(
            $invoice,
            (float) $validated['amount'],
            CarbonImmutable::parse($validated['paid_at'], config('app.timezone')),
            $validated['method'],
            $validated['reference'] ?? null,
            $request->user(),
        );
        $document = "{$invoice->series}-{$invoice->number}";
        AuditLog::record('invoice.payment_recorded', "Registró un cobro de {$invoice->money($payment->amount)} de la factura {$document}", $invoice, ['payment_id' => $payment->id, 'amount' => (float) $payment->amount]);

        $state = Receivables::state($invoice->fresh());

        return back()->with('success', $state['status'] === 'paid'
            ? "Cobro registrado: la factura {$document} quedó pagada."
            : "Cobro registrado. Saldo pendiente: {$invoice->money($state['outstanding'])}.");
    }

    public function destroy(Request $request, Invoice $invoice, int $paymentId): RedirectResponse
    {
        abort_unless($request->user()->role === 'admin', 403, 'Solo un administrador puede anular cobros.');
        $payment = ReceivablePayment::where('invoice_id', $invoice->id)->findOrFail($paymentId);

        Receivables::delete($payment);
        AuditLog::record('invoice.payment_deleted', "Anuló un cobro de {$invoice->money($payment->amount)} del {$payment->paid_at->format('d/m/Y')} de la factura {$invoice->series}-{$invoice->number}", $invoice, ['payment_id' => $payment->id]);

        return back()->with('success', 'Cobro anulado.');
    }
}
