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
        ]);

        $creditNote = $action->issueFullCreditNote(
            $request->user()->company,
            $invoice,
            $validated['reason_code'],
            $validated['reason_desc'],
        );

        return redirect("/invoices/{$creditNote->id}")->with('success', 'Nota de Crédito emitida.');
    }
}
