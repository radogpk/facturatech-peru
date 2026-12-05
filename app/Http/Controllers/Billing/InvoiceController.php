<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Jobs\SendInvoiceToSunatJob;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Item;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\CreditNoteBalance;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use App\Support\ExchangeRate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InvoiceController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Invoices/Index', [
            'invoices' => Invoice::with('customer')->latest('id')->get(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Invoices/Create', [
            'customers' => Customer::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'prefill' => $request->session()->get('prefill'),
            // Loaded after the page shows: SUNAT can be slow, and the user may type the rate anyway.
            'exchangeRate' => Inertia::defer(fn () => ExchangeRate::today()),
        ]);
    }

    public function store(Request $request, IssueInvoiceAction $action): RedirectResponse
    {
        $company = $request->user()->company;
        $validated = $request->validate([
            'doc_type' => ['required', 'in:01,03'],
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $company->id)],
            'quotation_id' => ['nullable', Rule::exists('quotations', 'id')->where('company_id', $company->id)],
            'service_order_id' => ['nullable', Rule::exists('service_orders', 'id')->where('company_id', $company->id)],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $company->id)],
            'items.*.unit_code' => ['required', 'in:NIU,ZZ'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.igv_type' => ['required', 'in:10,20,30'],
            'items.*.is_detraction_eligible' => ['boolean'],
            'items.*.detraction_code' => ['nullable', 'string', 'max:4'],
            ...IssueInvoiceAction::paymentRules(),
        ]);

        $lines = array_map(fn ($row) => new InvoiceLineDto(
            itemId: $row['item_id'] ?? null,
            unitCode: $row['unit_code'],
            description: $row['description'],
            quantity: (float) $row['quantity'],
            unitPrice: (float) $row['unit_price'],
            igvType: $row['igv_type'],
            isDetractionEligible: (bool) ($row['is_detraction_eligible'] ?? false),
            detractionCode: $row['detraction_code'] ?? null,
        ), $validated['items']);

        $invoice = $action->execute($company, new InvoiceInputDto(
            docType: $validated['doc_type'],
            customerId: (int) $validated['customer_id'],
            items: $lines,
            quotationId: $validated['quotation_id'] ?? null,
            serviceOrderId: $validated['service_order_id'] ?? null,
            currency: $validated['currency'] ?? 'PEN',
            exchangeRate: isset($validated['exchange_rate']) ? (float) $validated['exchange_rate'] : null,
            paymentMethod: $validated['payment_method'] ?? 'contado',
            installments: $validated['installments'] ?? [],
        ));

        return redirect("/invoices/{$invoice->id}")->with('success', 'Comprobante emitido.');
    }

    public function show(Invoice $invoice): Response
    {
        $invoice->load(['customer', 'items', 'relatedInvoice']);
        $balance = $invoice->doc_type === '07' ? null : CreditNoteBalance::for($invoice);

        return Inertia::render('Invoices/Show', [
            'invoice' => $invoice,
            'creditNotes' => $balance?->notes->map(fn (Invoice $note) => [
                'id' => $note->id,
                'series' => $note->series,
                'number' => $note->number,
                'total' => $note->total,
                'reason_code' => $note->credit_note_reason_code,
                'sunat_status' => $note->sunat_status,
            ])->values() ?? [],
            'creditBalance' => $balance ? [
                'can_issue_full' => $balance->canIssueFull(),
                'can_issue_partial' => $balance->fullNote === null && $balance->hasPendingQuantities(),
                'lines' => $balance->lines(),
            ] : null,
        ]);
    }

    public function retry(Invoice $invoice): RedirectResponse
    {
        if (in_array($invoice->sunat_status, ['pending_send', 'pending_cdr_recovery'], true)) {
            $invoice->update(['next_retry_at' => now()]);
            AuditLog::record('invoice.retry_requested', "Pidió reintentar el envío de {$invoice->series}-{$invoice->number} a SUNAT", $invoice);
            SendInvoiceToSunatJob::dispatch($invoice->id);
        }

        return back();
    }
}
