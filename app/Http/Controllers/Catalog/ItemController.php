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
        Item::create($this->validatePayload($request));

        return back()->with('success', 'Ítem guardado.');
    }

    public function update(Request $request, Item $item): RedirectResponse
    {
        $item->update($this->validatePayload($request, $item));

        return back()->with('success', 'Ítem actualizado.');
    }

    public function toggle(Item $item): RedirectResponse
    {
        $item->update(['is_active' => ! $item->is_active]);

        return back()->with('success', $item->is_active ? 'Ítem activado.' : 'Ítem desactivado.');
    }

    private function validatePayload(Request $request, ?Item $item = null): array
    {
        return $request->validate([
            'type' => ['required', 'in:product,service'],
            'code' => [
                'required',
                'string',
                'max:40',
                Rule::unique('items', 'code')
                    ->ignore($item?->id)
                    ->where(fn ($query) => $query->where('company_id', $request->user()->company_id)),
            ],
            'name' => ['required', 'string', 'max:255'],
            'unit_code' => ['required', 'in:NIU,ZZ'],
            'price_pen' => ['required', 'numeric', 'min:0.01'],
            'igv_type' => ['required', 'in:10,20,30'],
            'is_detraction_eligible' => ['boolean'],
            'detraction_code' => ['nullable', 'string', 'max:4'],
        ]);
    }
}
