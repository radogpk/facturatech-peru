<?php

namespace App\Http\Controllers\ServiceDesk;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ServiceOrder;
use App\Modules\ServiceDesk\Services\SequentialCodeGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ServiceOrderController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('ServiceOrders/Index', [
            'orders' => ServiceOrder::with('customer')->latest()->get(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('ServiceOrders/Form', [
            'customers' => Customer::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, SequentialCodeGenerator $codeGenerator): RedirectResponse
    {
        $companyId = $request->user()->company_id;
        $validated = $request->validate([
            'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'device_type' => ['required', 'string', 'max:60'],
            'brand_model' => ['required', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:80'],
            'problem_description' => ['required', 'string'],
            'estimated_total' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($companyId, $validated, $codeGenerator): void {
            ServiceOrder::create([
                ...$validated,
                'code' => $codeGenerator->next($companyId, ServiceOrder::class, 'OS'),
                'status' => 'received',
                'received_at' => now(),
            ]);
        });

        return redirect('/service-orders')->with('success', 'Orden registrada.');
    }

    public function updateStatus(Request $request, ServiceOrder $order): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:received,diagnosing,waiting_parts,ready,delivered,cancelled'],
            'diagnosis' => ['nullable', 'string'],
        ]);

        $order->update([
            'status' => $validated['status'],
            'diagnosis' => array_key_exists('diagnosis', $validated)
                ? $validated['diagnosis']
                : $order->diagnosis,
            'delivered_at' => $validated['status'] === 'delivered'
                ? ($order->delivered_at ?? now())
                : $order->delivered_at,
        ]);

        return back()->with('success', 'Estado actualizado.');
    }
}
