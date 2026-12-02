<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CreditNoteController extends Controller
{
    public function store(Request $request, Invoice $invoice, IssueInvoiceAction $action): RedirectResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', 'in:01,02,03,06,07'],
            'reason_desc' => ['required', 'string', 'max:255'],
        ]);

        $invoice->load('items');
        $lines = $invoice->items->map(fn ($item) => new InvoiceLineDto(
            itemId: $item->item_id,
            unitCode: $item->unit_code,
            description: $item->description,
            quantity: (float) $item->quantity,
            unitPrice: (float) $item->unit_price,
            igvType: $item->igv_type,
            isDetractionEligible: (bool) $item->is_detraction_eligible,
            detractionCode: $item->detraction_code,
        ))->all();

        $creditNote = $action->execute($request->user()->company, new InvoiceInputDto(
            docType: '07',
            customerId: $invoice->customer_id,
            items: $lines,
            relatedInvoiceId: $invoice->id,
            creditNoteReasonCode: $validated['reason_code'],
            creditNoteReasonDesc: $validated['reason_desc'],
        ));

        return redirect("/invoices/{$creditNote->id}")->with('success', 'Nota de Crédito emitida.');
    }
}
