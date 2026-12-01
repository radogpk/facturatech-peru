<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Modules\Contacts\Services\CachedDocumentLookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Customers/Index', [
            'customers' => Customer::latest()->get(),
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
}
