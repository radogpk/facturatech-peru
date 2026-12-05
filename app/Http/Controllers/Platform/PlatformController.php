<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\AccountInvitation;
use App\Support\Subscription;
use App\Support\SystemHealth;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operator view across every tenant: who is set up, how much they issue, and which documents need help.
 * Uses raw/unscoped queries on purpose: the platform admin may also belong to a company of their own.
 */
class PlatformController extends Controller
{
    private const PENDING = ['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'];

    private const PROBLEM = ['rejected', 'failed_permanent'];

    /**
     * Per-company figures, computed so the cost grows with this month's documents and the open ones,
     * not with every document ever issued: each query reads only the rows its index selects.
     * Usage and sales count real documents only, not beta tests.
     *
     * @return Collection<int, object{month_count: int, month_billable: int, month_total: float, pending_count: int, problem_count: int, last_issued_at: ?string}>
     */
    private function invoiceStats(): Collection
    {
        $month = DB::table('invoices')
            ->selectRaw("company_id, COUNT(*) AS month_count,
                SUM(CASE WHEN doc_type IN ('01','03') THEN 1 ELSE 0 END) AS month_billable,
                SUM(CASE WHEN doc_type IN ('01','03') THEN total * COALESCE(exchange_rate, 1) ELSE 0 END) AS month_total")
            ->where('sunat_env', 'prod')
            ->where('issued_at', '>=', now()->startOfMonth())
            ->groupBy('company_id')
            ->get()
            ->keyBy('company_id');

        $open = DB::table('invoices')
            ->selectRaw('company_id, sunat_status, COUNT(*) AS total')
            ->where('sunat_env', 'prod')
            ->whereIn('sunat_status', [...self::PENDING, ...self::PROBLEM])
            ->groupBy('company_id', 'sunat_status')
            ->get()
            ->groupBy('company_id');

        // One index lookup per company instead of scanning every document for its latest date.
        $lastIssued = DB::table('companies')
            ->selectRaw("id, (SELECT MAX(issued_at) FROM invoices WHERE invoices.company_id = companies.id AND invoices.sunat_env = 'prod') AS last_issued_at")
            ->pluck('last_issued_at', 'id');

        return $lastIssued->map(function (?string $lastIssuedAt, int $companyId) use ($month, $open) {
            $statuses = collect($open->get($companyId, []))->pluck('total', 'sunat_status');

            return (object) [
                'month_count' => (int) ($month->get($companyId)->month_count ?? 0),
                'month_billable' => (int) ($month->get($companyId)->month_billable ?? 0),
                'month_total' => (float) ($month->get($companyId)->month_total ?? 0),
                'pending_count' => (int) $statuses->only(self::PENDING)->sum(),
                'problem_count' => (int) $statuses->only(self::PROBLEM)->sum(),
                'last_issued_at' => $lastIssuedAt,
            ];
        });
    }

    public function index(): Response
    {
        $invoiceStats = $this->invoiceStats();

        $userCounts = DB::table('users')
            ->whereNotNull('company_id')
            ->selectRaw('company_id, COUNT(*) AS total')
            ->groupBy('company_id')
            ->pluck('total', 'company_id');

        $tokenCounts = DB::table('api_tokens')
            ->whereNull('revoked_at')
            ->selectRaw('company_id, COUNT(*) AS total')
            ->groupBy('company_id')
            ->pluck('total', 'company_id');

        // Few rows per merchant (one per renewal): the latest five are enough to see the history.
        $payments = SubscriptionPayment::query()->orderByDesc('paid_at')->orderByDesc('id')->get()->groupBy('company_id');

        $companies = Company::query()->orderBy('razon_social')->get()->map(function (Company $company) use ($invoiceStats, $userCounts, $tokenCounts, $payments) {
            $stats = $invoiceStats->get($company->id);
            $subscription = Subscription::state($company);

            return [
                'id' => $company->id,
                'ruc' => $company->ruc,
                'razon_social' => $company->razon_social,
                'sunat_env' => $company->sunat_env,
                'ready_to_issue' => $company->isReadyToIssue(),
                'cdt_expires_at' => $company->cdt_expires_at?->toDateString(),
                'cdt_expiring_soon' => (bool) ($company->cdt_expires_at && $company->cdt_expires_at->lte(now()->addDays(30))),
                'is_active' => $company->is_active,
                'monthly_quota' => $company->monthly_quota,
                'month_billable' => (int) ($stats->month_billable ?? 0),
                'suspended_reason' => $company->suspended_reason,
                'users_count' => (int) ($userCounts[$company->id] ?? 0),
                'active_tokens' => (int) ($tokenCounts[$company->id] ?? 0),
                'month_count' => (int) ($stats->month_count ?? 0),
                'month_total' => round((float) ($stats->month_total ?? 0), 2),
                'pending_count' => (int) ($stats->pending_count ?? 0),
                'problem_count' => (int) ($stats->problem_count ?? 0),
                'last_issued_at' => $stats?->last_issued_at,
                'subscription' => [
                    ...$subscription,
                    'plan_price' => $company->plan_price !== null ? (float) $company->plan_price : null,
                    'billing_months' => $company->billing_months,
                    'payments' => $payments->get($company->id, collect())->take(5)->map(fn (SubscriptionPayment $payment) => [
                        'id' => $payment->id,
                        'amount' => (float) $payment->amount,
                        'paid_at' => $payment->paid_at->toDateString(),
                        'period_from' => $payment->period_from->toDateString(),
                        'period_to' => $payment->period_to->toDateString(),
                        'method' => SubscriptionPayment::METHODS[$payment->method] ?? $payment->method,
                        'reference' => $payment->reference,
                    ])->values(),
                ],
            ];
        });

        $yearRevenue = (float) SubscriptionPayment::where('paid_at', '>=', Subscription::today()->subYear())->sum('amount');

        $attention = Invoice::withoutGlobalScopes()
            ->with(['company:id,ruc,razon_social'])
            ->where(function ($query) {
                $query->where(fn ($q) => $q->whereIn('sunat_status', self::PROBLEM)->where('updated_at', '>=', now()->subDays(30)))
                    ->orWhere(fn ($q) => $q->whereIn('sunat_status', self::PENDING)->where('sunat_deadline_at', '<=', now()->addDay()));
            })
            ->orderBy('sunat_deadline_at')
            ->limit(100)
            ->get()
            ->map(fn (Invoice $invoice) => [
                'id' => $invoice->id,
                'company' => $invoice->company?->razon_social,
                'ruc' => $invoice->company?->ruc,
                'document_number' => "{$invoice->series}-{$invoice->number}",
                'total' => $invoice->total,
                'sunat_status' => $invoice->sunat_status,
                'sunat_code' => $invoice->sunat_code,
                'sunat_message' => $invoice->sunat_message,
                'sunat_deadline_at' => $invoice->sunat_deadline_at?->toIso8601String(),
                'retry_count' => $invoice->retry_count,
            ]);

        return Inertia::render('Platform/Index', [
            'companies' => $companies,
            'attention' => $attention,
            'health' => SystemHealth::checks(),
            'pendingOwners' => User::query()
                ->whereNull('company_id')
                ->where('is_platform_admin', false)
                ->orderByDesc('created_at')
                ->get(['id', 'name', 'email', 'created_at'])
                ->map(fn (User $user) => [...$user->only(['id', 'name', 'email']), 'invited_at' => $user->created_at?->toIso8601String()]),
            'inviteLink' => request()->session()->get('inviteLink'),
            'totals' => [
                'companies' => $companies->count(),
                'active' => $companies->where('is_active', true)->count(),
                'ready' => $companies->where('ready_to_issue', true)->count(),
                'month_count' => $companies->sum('month_count'),
                'month_total' => round($companies->sum('month_total'), 2),
                'due_soon' => $companies->where('subscription.status', 'due_soon')->count(),
                'expired' => $companies->where('subscription.status', 'expired')->count(),
                'year_revenue' => round($yearRevenue, 2),
            ],
            'paymentMethods' => SubscriptionPayment::METHODS,
            'monthOptions' => Subscription::MONTH_OPTIONS,
        ]);
    }

    public function suspend(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $company = Company::findOrFail($id);

        $company->forceFill([
            'is_active' => false,
            'suspended_reason' => $validated['reason'],
            'suspended_at' => now(),
        ])->save();
        AuditLog::record('company.suspended', "Suspendió {$company->razon_social}: {$validated['reason']}", $company, ['reason' => $validated['reason']], $company->id);

        return back()->with('success', "{$company->razon_social} fue suspendida. Sus comprobantes ya emitidos se siguen enviando a SUNAT.");
    }

    public function updateQuota(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate(['monthly_quota' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $company = Company::findOrFail($id);

        $previousQuota = $company->monthly_quota;
        $company->forceFill(['monthly_quota' => $validated['monthly_quota'] ?? null])->save();
        AuditLog::record('company.plan_changed', "Cambió el plan de {$company->razon_social} a ".($company->monthly_quota ? "{$company->monthly_quota} comprobantes al mes" : 'sin límite'), $company, ['from' => $previousQuota, 'to' => $company->monthly_quota], $company->id);

        return back()->with('success', $company->monthly_quota
            ? "Plan de {$company->razon_social}: {$company->monthly_quota} comprobantes al mes."
            : "Plan de {$company->razon_social}: sin límite.");
    }

    public function recordPayment(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0', 'max:100000'],
            'months' => ['required', 'integer', Rule::in(Subscription::MONTH_OPTIONS)],
            'method' => ['required', Rule::in(array_keys(SubscriptionPayment::METHODS))],
            'reference' => ['nullable', 'string', 'max:100'],
            'paid_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.Subscription::today()->toDateString(), 'after:'.Subscription::today()->subYears(3)->toDateString()],
        ], [
            'paid_at.before_or_equal' => 'La fecha de pago no puede ser futura.',
        ]);
        $company = Company::findOrFail($id);

        $payment = Subscription::recordPayment(
            $company,
            (float) $validated['amount'],
            (int) $validated['months'],
            $validated['method'],
            $validated['reference'] ?? null,
            CarbonImmutable::parse($validated['paid_at'], config('app.timezone')),
            $request->user(),
        );
        $until = $payment->period_to->format('d/m/Y');
        AuditLog::record('company.payment_recorded', 'Registró el pago de S/ '.number_format((float) $payment->amount, 2)." de {$company->razon_social}, vigente hasta el {$until}", $company, ['payment_id' => $payment->id, 'amount' => (float) $payment->amount, 'period_to' => $payment->period_to->toDateString()], $company->id);

        return back()->with('success', "Pago registrado: {$company->razon_social} queda al día hasta el {$until}.");
    }

    public function deletePayment(int $id, int $paymentId): RedirectResponse
    {
        $payment = SubscriptionPayment::where('company_id', $id)->findOrFail($paymentId);
        $company = $payment->company;

        Subscription::deletePayment($payment);
        AuditLog::record('company.payment_deleted', 'Anuló el pago de S/ '.number_format((float) $payment->amount, 2)." de {$company->razon_social} del {$payment->paid_at->format('d/m/Y')}", $company, ['payment_id' => $payment->id], $company->id);

        return back()->with('success', 'Pago anulado. '.($company->fresh()->paid_until ? 'Vigente hasta el '.$company->fresh()->paid_until->format('d/m/Y').'.' : 'El comercio queda sin periodo pagado.'));
    }

    /** New merchant owner: they register their own company (RUC, certificate, SOL user) on first login. */
    public function inviteOwner(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
        ], [
            'email.unique' => 'Ese correo ya tiene una cuenta.',
        ]);

        $user = AccountInvitation::create([...$validated, 'company_id' => null, 'role' => 'admin']);
        AuditLog::record('owner.invited', "Invitó al comercio de {$user->email}", $user);

        return $this->withInviteLink($user, AccountInvitation::send($user), "Invitación creada para {$user->email}.");
    }

    public function resendInvite(int $id): RedirectResponse
    {
        $user = $this->pendingOwner($id);

        return $this->withInviteLink($user, AccountInvitation::send($user), "Nuevo enlace generado para {$user->email}.");
    }

    public function cancelInvite(int $id): RedirectResponse
    {
        $user = $this->pendingOwner($id);
        $user->delete();
        AuditLog::record('owner.invitation_cancelled', "Canceló la invitación de {$user->email}", null, ['email' => $user->email]);

        return redirect('/platform')->with('success', "Invitación de {$user->email} cancelada.");
    }

    /** Only owners who have not registered a company yet: anyone else is managed from their own team page. */
    private function pendingOwner(int $id): User
    {
        return User::query()->whereNull('company_id')->where('is_platform_admin', false)->findOrFail($id);
    }

    private function withInviteLink(User $user, string $link, string $message): RedirectResponse
    {
        return redirect('/platform')
            ->with('inviteLink', ['email' => $user->email, 'url' => $link])
            ->with('success', $message);
    }

    public function reactivate(int $id): RedirectResponse
    {
        $company = Company::findOrFail($id);

        $company->forceFill([
            'is_active' => true,
            'suspended_reason' => null,
            'suspended_at' => null,
        ])->save();
        AuditLog::record('company.reactivated', "Reactivó {$company->razon_social}", $company, [], $company->id);

        return back()->with('success', "{$company->razon_social} fue reactivada.");
    }
}
