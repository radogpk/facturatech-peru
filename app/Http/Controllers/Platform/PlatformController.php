<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\User;
use App\Support\AccountInvitation;
use App\Support\SystemHealth;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function index(): Response
    {
        $monthStart = now()->startOfMonth();
        $pending = "'".implode("','", self::PENDING)."'";
        $problem = "'".implode("','", self::PROBLEM)."'";

        $invoiceStats = DB::table('invoices')
            ->selectRaw("company_id,
                SUM(CASE WHEN issued_at >= ? THEN 1 ELSE 0 END) AS month_count,
                SUM(CASE WHEN issued_at >= ? AND doc_type IN ('01','03') THEN 1 ELSE 0 END) AS month_billable,
                SUM(CASE WHEN issued_at >= ? AND doc_type IN ('01','03') THEN total * COALESCE(exchange_rate, 1) ELSE 0 END) AS month_total,
                SUM(CASE WHEN sunat_status IN ({$pending}) THEN 1 ELSE 0 END) AS pending_count,
                SUM(CASE WHEN sunat_status IN ({$problem}) THEN 1 ELSE 0 END) AS problem_count,
                MAX(issued_at) AS last_issued_at", [$monthStart, $monthStart, $monthStart])
            ->where('sunat_env', 'prod') // usage and sales are real documents only, not beta tests
            ->groupBy('company_id')
            ->get()
            ->keyBy('company_id');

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

        $companies = Company::query()->orderBy('razon_social')->get()->map(function (Company $company) use ($invoiceStats, $userCounts, $tokenCounts) {
            $stats = $invoiceStats->get($company->id);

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
            ];
        });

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
            ],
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
