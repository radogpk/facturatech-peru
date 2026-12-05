<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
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
            'items' => ['required_if:reason_code,07', 'array'],
            'items.*.line_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ]);

        $creditNote = $action->issueCreditNote(
            $request->user()->company,
            $invoice,
            $validated['reason_code'],
            $validated['reason_desc'],
            collect($validated['items'] ?? [])->mapWithKeys(fn ($row) => [(int) $row['line_id'] => (float) $row['quantity']])->all(),
        );

        return redirect("/invoices/{$creditNote->id}")->with('success', 'Nota de Crédito emitida.');
    }
}
