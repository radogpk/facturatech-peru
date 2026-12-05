<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\InvoiceApiResource;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Modules\BillingCore\DTOs\InvoiceInputDto;
use App\Modules\BillingCore\DTOs\InvoiceLineDto;
use App\Modules\BillingCore\Services\IssueInvoiceAction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * Integration API used by external systems (e.g. the delivery app) to issue CPE for the token's company.
 * Every query filters by company_id explicitly; route model binding is not used on purpose.
 */
class InvoiceApiController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $company = $this->company($request);

        return response()->json(['data' => [
            'ruc' => $company->ruc,
            'razon_social' => $company->razon_social,
            'sunat_env' => $company->sunat_env,
            'ready_to_issue' => $company->isReadyToIssue(),
            'webhook_configured' => ! empty($company->webhook_url),
        ]]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'external_id' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $invoices = Invoice::withoutGlobalScopes()
            ->where('company_id', $this->company($request)->id)
            ->when($validated['external_id'] ?? null, fn ($q, $v) => $q->where('external_id', $v))
            ->when($validated['status'] ?? null, fn ($q, $v) => $q->where('sunat_status', $v))
            ->latest('id')
            ->paginate($validated['per_page'] ?? 25);

        return InvoiceApiResource::collection($invoices);
    }

    public function show(Request $request, int $id): InvoiceApiResource
    {
        return new InvoiceApiResource($this->findOwned($request, $id));
    }

    public function store(Request $request, IssueInvoiceAction $action): JsonResponse
    {
        $company = $this->company($request);
        $validated = $request->validate([
            'external_id' => ['required', 'string', 'max:100'],
            'doc_type' => ['required', 'in:01,03'],
            'customer' => ['nullable', 'array'],
            'customer.doc_type' => ['required_with:customer', 'in:0,1,4,6,7'],
            'customer.doc_number' => ['required_with:customer', 'string', 'max:15'],
            'customer.name' => ['required_with:customer', 'string', 'max:255'],
            'customer.address' => ['nullable', 'string', 'max:255'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer.phone' => ['nullable', 'string', 'max:30'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0.01'],
            'items.*.unit_code' => ['nullable', 'in:NIU,ZZ'],
            'items.*.igv_type' => ['nullable', 'in:10,20,30'],
            ...IssueInvoiceAction::paymentRules(),
        ]);

        if ($existing = $this->findByExternalId($company, $validated['external_id'])) {
            return $this->replayed($existing);
        }

        $this->ensureReadyToIssue($company);
        $customer = $this->resolveCustomer($company, $validated['doc_type'], $validated['customer'] ?? null);

        $lines = array_map(fn (array $row) => new InvoiceLineDto(
            itemId: null,
            unitCode: $row['unit_code'] ?? 'NIU',
            description: $row['description'],
            quantity: (float) $row['quantity'],
            unitPrice: (float) $row['unit_price'],
            igvType: $row['igv_type'] ?? '10',
            isDetractionEligible: false,
            detractionCode: null,
        ), $validated['items']);

        try {
            $invoice = $action->execute($company, new InvoiceInputDto(
                docType: $validated['doc_type'],
                customerId: $customer->id,
                items: $lines,
                externalId: $validated['external_id'],
                channel: 'api',
                currency: $validated['currency'] ?? 'PEN',
                exchangeRate: isset($validated['exchange_rate']) ? (float) $validated['exchange_rate'] : null,
                paymentMethod: $validated['payment_method'] ?? 'contado',
                installments: $validated['installments'] ?? [],
            ));
        } catch (UniqueConstraintViolationException) {
            // A concurrent request with the same external_id won the race.
            return $this->replayed($this->findByExternalId($company, $validated['external_id']));
        }

        return (new InvoiceApiResource($invoice->fresh()))->response()->setStatusCode(201);
    }

    public function storeCreditNote(Request $request, IssueInvoiceAction $action, int $id): JsonResponse
    {
        $company = $this->company($request);
        $validated = $request->validate([
            'external_id' => ['required', 'string', 'max:100'],
            'reason_code' => ['required', 'in:01,02,03,06,07'],
            'reason_desc' => ['required', 'string', 'max:255'],
            'items' => ['required_if:reason_code,07', 'array', 'max:200'],
            'items.*.line_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:99999999'],
        ]);

        if ($existing = $this->findByExternalId($company, $validated['external_id'])) {
            return $this->replayed($existing);
        }

        $original = $this->findOwned($request, $id);
        $this->ensureReadyToIssue($company);

        try {
            $creditNote = $action->issueCreditNote(
                $company,
                $original,
                $validated['reason_code'],
                $validated['reason_desc'],
                collect($validated['items'] ?? [])->mapWithKeys(fn ($row) => [(int) $row['line_id'] => (float) $row['quantity']])->all(),
                $validated['external_id'],
                'api',
            );
        } catch (UniqueConstraintViolationException) {
            return $this->replayed($this->findByExternalId($company, $validated['external_id']));
        }

        return (new InvoiceApiResource($creditNote->fresh()))->response()->setStatusCode(201);
    }

    private function company(Request $request): Company
    {
        return $request->attributes->get('company');
    }

    private function findOwned(Request $request, int $id): Invoice
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $this->company($request)->id)
            ->findOrFail($id);
    }

    private function findByExternalId(Company $company, string $externalId): ?Invoice
    {
        return Invoice::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('sunat_env', $company->sunat_env)
            ->where('external_id', $externalId)
            ->first();
    }

    private function replayed(Invoice $invoice): JsonResponse
    {
        return (new InvoiceApiResource($invoice))->response()
            ->setStatusCode(200)
            ->header('Idempotent-Replayed', 'true');
    }

    private function ensureReadyToIssue(Company $company): void
    {
        if (! $company->isReadyToIssue()) {
            abort(response()->json([
                'message' => 'La empresa aún no tiene certificado digital o usuario SOL configurado.',
            ], 409));
        }
    }

    /** @param array<string, string|null>|null $data */
    private function resolveCustomer(Company $company, string $docType, ?array $data): Customer
    {
        if ($docType === '01' && ($data['doc_type'] ?? null) !== '6') {
            throw ValidationException::withMessages([
                'customer.doc_type' => 'La Factura requiere un cliente con RUC (doc_type 6).',
            ]);
        }

        if ($data === null || $data['doc_type'] === '0') {
            return Customer::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $company->id, 'doc_type' => '0', 'doc_number' => '00000000'],
                ['name' => 'CLIENTES VARIOS'],
            );
        }

        $formatRule = match ($data['doc_type']) {
            '6' => '/^(10|15|17|20)\d{9}$/',
            '1' => '/^\d{8}$/',
            default => '/^[A-Za-z0-9-]{4,15}$/',
        };
        if (! preg_match($formatRule, (string) $data['doc_number'])) {
            throw ValidationException::withMessages([
                'customer.doc_number' => 'El número de documento no tiene un formato válido para su tipo.',
            ]);
        }

        $customer = Customer::withoutGlobalScopes()->firstOrNew([
            'company_id' => $company->id,
            'doc_type' => $data['doc_type'],
            'doc_number' => $data['doc_number'],
        ]);

        $customer->name = $data['name'];
        foreach (['address', 'email', 'phone'] as $field) {
            if (! empty($data[$field])) {
                $customer->{$field} = $data[$field];
            }
        }
        $customer->save();

        return $customer;
    }
}
