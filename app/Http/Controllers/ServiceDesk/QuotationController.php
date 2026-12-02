<?php

namespace App\Http\Controllers\ServiceDesk;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Quotation;
use App\Modules\ServiceDesk\Services\QuotationToInvoiceMapper;
use App\Modules\ServiceDesk\Services\SequentialCodeGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class QuotationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Quotations/Index', [
            'quotations' => Quotation::with('customer')->latest()->get(),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Quotations/Create', [
            'customers' => Customer::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'serviceOrderId' => $request->query('service_order_id') ? (int) $request->query('service_order_id') : null,
        ]);
    }

    public function store(Request $request, SequentialCodeGenerator $codeGenerator): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'service_order_id' => ['nullable', Rule::exists('service_orders', 'id')->where('company_id', $companyId)],
            'valid_until' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['nullable', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'items.*.unit_code' => ['required', 'in:NIU,ZZ'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.igv_type' => ['required', 'in:10,20,30'],
            'items.*.is_detraction_eligible' => ['boolean'],
            'items.*.detraction_code' => ['nullable', 'string', 'max:4'],
        ]);

        DB::transaction(function () use ($companyId, $validated, $codeGenerator): void {
            $subtotal = 0.0;
            $igv = 0.0;
            $total = 0.0;
            $lines = [];

            foreach ($validated['items'] as $row) {
                $lineTotal = round($row['quantity'] * $row['unit_price'], 2);
                $lineBase = $row['igv_type'] === '10' ? round($lineTotal / 1.18, 2) : $lineTotal;
                $lineIgv = round($lineTotal - $lineBase, 2);
                $subtotal = round($subtotal + $lineBase, 2);
                $igv = round($igv + $lineIgv, 2);
                $total = round($total + $lineTotal, 2);
                $lines[] = [
                    ...$row,
                    'is_detraction_eligible' => (bool) ($row['is_detraction_eligible'] ?? false),
                    'detraction_code' => $row['detraction_code'] ?? null,
                    'line_total' => $lineTotal,
                ];
            }

            $quotation = Quotation::create([
                'customer_id' => $validated['customer_id'],
                'service_order_id' => $validated['service_order_id'] ?? null,
                'code' => $codeGenerator->next($companyId, Quotation::class, 'COT'),
                'valid_until' => $validated['valid_until'],
                'currency' => 'PEN',
                'subtotal' => $subtotal,
                'igv' => $igv,
                'total' => $total,
                'notes' => $validated['notes'] ?? null,
                'status' => 'sent',
                'public_token' => Str::random(48),
            ]);
            $quotation->items()->createMany($lines);
        });

        return redirect('/quotations')->with('success', 'Cotización generada.');
    }

    public function convert(Request $request, Quotation $quotation, QuotationToInvoiceMapper $mapper): Response
    {
        $request->validate([
            'doc_type' => ['nullable', 'in:01,03'],
        ]);

        $docType = $request->query('doc_type') ?: ($quotation->customer->doc_type === '6' ? '01' : '03');

        return Inertia::render('Invoices/Create', [
            'customers' => Customer::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'prefill' => $mapper->fromQuotation($quotation, $docType),
        ]);
    }
}
