<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\ServiceOrder;
use App\Modules\BillingCore\Services\CreditNoteBalance;
use App\Modules\BillingCore\Services\Receivables;
use App\Modules\Contacts\Services\CachedDocumentLookupService;
use App\Support\TextSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public const PER_PAGE = 30;

    /** Paginated and searched in the database: a directory of thousands of customers stays fast. */
    public function index(Request $request): Response
    {
        $company = $request->user()->company;
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);

        $customers = Customer::query()
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $q) use ($search) {
                $q->where('doc_number', 'like', TextSearch::escapeLike($search).'%');
                TextSearch::orContains($q, 'name', $search);
                TextSearch::orContains($q, 'phone', $search);
                TextSearch::orContains($q, 'email', $search);
            }))
            ->withCount(['invoices' => fn (Builder $q) => $q->whereIn('doc_type', ['01', '03'])])
            ->withExists(['invoices as owes' => fn (Builder $q) => $q->whereIn('id', Receivables::openQuery($company)->select('id'))])
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'filters' => ['q' => $search],
        ]);
    }

    /** The customer's record: what they bought, what they owe and their equipment in the workshop. */
    public function show(Request $request, Customer $customer): Response
    {
        $company = $request->user()->company;
        $sales = $customer->invoices()
            ->where('sunat_env', $company->sunat_env)
            ->whereNotIn('sunat_status', CreditNoteBalance::VOID_STATUSES);

        $inSoles = "ROUND(total * CASE WHEN currency = 'PEN' THEN 1 ELSE COALESCE(exchange_rate, 1) END, 2)";
        $totals = (clone $sales)
            ->selectRaw("COALESCE(SUM(CASE WHEN doc_type IN ('01','03') THEN {$inSoles} ELSE 0 END), 0) AS billed")
            ->selectRaw("COALESCE(SUM(CASE WHEN doc_type = '07' THEN {$inSoles} ELSE 0 END), 0) AS credited")
            ->selectRaw("COUNT(*) FILTER (WHERE doc_type IN ('01','03')) AS documents")
            ->selectRaw("MAX(issue_date) FILTER (WHERE doc_type IN ('01','03')) AS last_purchase")
            ->toBase()
            ->first();

        $open = Receivables::openQuery($company)
            ->where('customer_id', $customer->id)
            ->with(['receivablePayments', 'creditNotes'])
            ->orderBy('id')
            ->get()
            ->map(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'series' => $invoice->series,
                'number' => $invoice->number,
                'currency' => $invoice->currency,
                'receivable' => Receivables::state($invoice),
            ])
            ->filter(fn (array $row) => $row['receivable']['status'] !== 'paid')
            ->values();

        $documents = $customer->invoices()
            ->select(['id', 'doc_type', 'series', 'number', 'issue_date', 'currency', 'total', 'sunat_status', 'sunat_env', 'payment_method', 'settled_at'])
            ->orderByDesc('id')
            ->paginate(15, pageName: 'docs')
            ->withQueryString();

        return Inertia::render('Customers/Show', [
            'customer' => $customer,
            'identityLocked' => $customer->invoices()->exists(),
            'stats' => [
                'billed' => round((float) $totals->billed - (float) $totals->credited, 2),
                'documents' => (int) $totals->documents,
                'last_purchase' => $totals->last_purchase,
            ],
            'debts' => $open,
            'debtTotals' => $open->groupBy('currency')->map(fn ($rows, $currency) => [
                'currency' => $currency,
                'outstanding' => round($rows->sum('receivable.outstanding'), 2),
                'overdue' => round($rows->sum('receivable.overdue'), 2),
            ])->values(),
            'documents' => $documents,
            'serviceOrders' => $customer->serviceOrders()
                ->latest('received_at')
                ->limit(10)
                ->get(['id', 'code', 'device_type', 'brand_model', 'serial_number', 'status', 'received_at', 'delivered_at'])
                ->map(fn (ServiceOrder $order) => [
                    ...$order->only(['id', 'code', 'device_type', 'brand_model', 'serial_number', 'status']),
                    'received_at' => $order->received_at?->toDateString(),
                    'delivered_at' => $order->delivered_at?->toDateString(),
                ]),
        ]);
    }

    public function lookup(Request $request, CachedDocumentLookupService $lookup): JsonResponse
    {
        $validated = $request->validate([
            'doc_type' => ['required', 'in:1,6'],
            'doc_number' => [
                'required',
                'string',
                $request->input('doc_type') === '6' ? 'digits:11' : 'digits:8',
            ],
        ]);

        return response()->json($lookup->findOrFetch($validated['doc_type'], $validated['doc_number']));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'doc_type' => ['required', 'in:0,1,4,6,7'],
            'doc_number' => ['required', 'string', 'max:15'],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        Customer::updateOrCreate(
            [
                'company_id' => $request->user()->company_id,
                'doc_type' => $validated['doc_type'],
                'doc_number' => $validated['doc_number'],
            ],
            $validated
        );

        return back()->with('success', 'Cliente guardado.');
    }

    /**
     * Name, address and contact details can always be corrected. The RUC/DNI cannot once documents were
     * issued to it: they were signed for that number, and a new number is a different customer.
     */
    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validate([
            'doc_type' => ['required', 'in:0,1,4,6,7'],
            'doc_number' => ['required', 'string', 'max:15', Rule::unique('customers')
                ->where('company_id', $customer->company_id)
                ->where('doc_type', $request->input('doc_type'))
                ->ignore($customer->id)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ], ['doc_number.unique' => 'Ya tienes otro cliente con ese documento.']);

        $identityChanged = $validated['doc_type'] !== $customer->doc_type || $validated['doc_number'] !== $customer->doc_number;
        if ($identityChanged && $customer->invoices()->exists()) {
            throw ValidationException::withMessages([
                'doc_number' => 'Este cliente ya tiene comprobantes emitidos con ese RUC/DNI: no se puede cambiar. Registra el nuevo documento como otro cliente.',
            ]);
        }

        $customer->fill($validated);
        $changed = array_keys($customer->getDirty());
        $customer->save();

        if ($changed !== []) {
            AuditLog::record('customer.updated', "Editó el cliente {$customer->name} (".implode(', ', $changed).')', $customer);
        }

        return back()->with('success', 'Cliente actualizado.');
    }
}
