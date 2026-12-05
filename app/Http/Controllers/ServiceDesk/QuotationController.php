<?php

namespace App\Http\Controllers\ServiceDesk;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Quotation;
use App\Models\ServiceOrder;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\TaxCalculator;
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
        $serviceOrderId = $request->query('service_order_id') ? (int) $request->query('service_order_id') : null;
        $serviceOrder = $serviceOrderId ? ServiceOrder::find($serviceOrderId) : null;

        return Inertia::render('Quotations/Create', [
            'customers' => Customer::orderBy('name')->get(),
            'items' => Item::where('is_active', true)->orderBy('name')->get(),
            'serviceOrderId' => $serviceOrder?->id,
            'prefillOrder' => $serviceOrder ? [
                'id' => $serviceOrder->id,
                'code' => $serviceOrder->code,
                'customer_id' => $serviceOrder->customer_id,
                'description' => trim(implode(' · ', array_filter([
                    $serviceOrder->code,
                    trim("{$serviceOrder->device_type} {$serviceOrder->brand_model}"),
                    $serviceOrder->diagnosis ?: $serviceOrder->problem_description,
                ]))),
                'estimated_total' => (float) $serviceOrder->estimated_total,
            ] : null,
        ]);
    }

    public function store(
        Request $request,
        SequentialCodeGenerator $codeGenerator,
        TaxCalculator $taxCalculator
    ): RedirectResponse {
        $companyId = $request->user()->company_id;
        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'service_order_id' => ['nullable', Rule::exists('service_orders', 'id')->where('company_id', $companyId)],
            'valid_until' => ['required', 'date'],
            'currency' => ['nullable', 'in:PEN,USD'],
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

        $lineDtos = array_map(
            fn (array $row) => new InvoiceLineDto(
                itemId: isset($row['item_id']) ? (int) $row['item_id'] : null,
                unitCode: $row['unit_code'],
                description: $row['description'],
                quantity: (float) $row['quantity'],
                unitPrice: (float) $row['unit_price'],
                igvType: $row['igv_type'],
                isDetractionEligible: (bool) ($row['is_detraction_eligible'] ?? false),
                detractionCode: $row['detraction_code'] ?? null,
            ),
            $validated['items'],
        );

        $calculation = $taxCalculator->calculate('03', $lineDtos, null);
        $lines = array_map(
            fn (array $computed) => [
                'item_id' => $computed['item_id'],
                'unit_code' => $computed['unit_code'],
                'description' => $computed['description'],
                'quantity' => $computed['quantity'],
                'unit_price' => $computed['unit_price'],
                'igv_type' => $computed['igv_type'],
                'is_detraction_eligible' => $computed['is_detraction_eligible'],
                'detraction_code' => $computed['detraction_code'],
                'line_total' => $computed['line_total'],
            ],
            $calculation->computedLines,
        );

        DB::transaction(function () use ($companyId, $validated, $codeGenerator, $calculation, $lines): void {
            $quotation = Quotation::create([
                'customer_id' => $validated['customer_id'],
                'service_order_id' => $validated['service_order_id'] ?? null,
                'code' => $codeGenerator->next($companyId, Quotation::class, 'COT'),
                'valid_until' => $validated['valid_until'],
                'currency' => $validated['currency'] ?? 'PEN',
                'subtotal' => $calculation->subtotal,
                'igv' => $calculation->igv,
                'total' => $calculation->total,
                'notes' => $validated['notes'] ?? null,
                'status' => 'sent',
                'public_token' => Str::random(48),
            ]);
            $quotation->items()->createMany($lines);
        });

        return redirect('/quotations')->with('success', 'Cotización generada.');
    }

    public function convert(
        Request $request,
        Quotation $quotation,
        QuotationToInvoiceMapper $mapper
    ): Response|RedirectResponse {
        if ($quotation->status === 'invoiced') {
            return redirect('/quotations')->with('error', "La cotización {$quotation->code} ya fue convertida a comprobante.");
        }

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
