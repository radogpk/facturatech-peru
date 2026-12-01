<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Item;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ItemController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Items/Index', [
            'items' => Item::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:product,service'],
            'code' => [
                'required',
                'string',
                'max:40',
                Rule::unique('items', 'code')->where(
                    fn ($query) => $query->where('company_id', $request->user()->company_id)
                ),
            ],
            'name' => ['required', 'string', 'max:255'],
            'unit_code' => ['required', 'in:NIU,ZZ'],
            'price_pen' => ['required', 'numeric', 'min:0.01'],
            'igv_type' => ['required', 'in:10,20,30'],
            'is_detraction_eligible' => ['boolean'],
            'detraction_code' => ['nullable', 'string', 'max:4'],
        ]);

        Item::create($validated);

        return back()->with('success', 'Ítem guardado.');
    }
}
