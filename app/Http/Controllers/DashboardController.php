<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $company = $request->user()?->company;

        if (! $company) {
            return Inertia::render('Dashboard', [
                'counters' => [
                    'pending_send' => 0,
                    'alert_over_48h' => 0,
                    'rejected' => 0,
                ],
                'cdtExpiringSoon' => false,
                'cdtExpiresAt' => null,
                'setup' => $request->user()?->is_platform_admin ? null : self::setupSteps(null),
                'recentInvoices' => [],
            ]);
        }

        return Inertia::render('Dashboard', [
            'counters' => [
                'pending_send' => Invoice::whereIn('sunat_status', ['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'])->count(),
                'alert_over_48h' => Invoice::whereIn('sunat_status', ['pending_send', 'pending_cdr_recovery'])
                    ->where('issued_at', '<=', now()->subHours(48))->count(),
                'rejected' => Invoice::whereIn('sunat_status', ['rejected', 'failed_permanent'])->count(),
            ],
            'cdtExpiringSoon' => (bool) ($company->cdt_expires_at && $company->cdt_expires_at->lte(now()->addDays(30))),
            'cdtExpiresAt' => $company->cdt_expires_at?->toDateString(),
            'setup' => $request->user()->role === 'admin' ? self::setupSteps($company) : null,
            'plan' => $company->monthly_quota ? ['used' => $company->monthlyUsage(), 'quota' => $company->monthly_quota] : null,
            'recentInvoices' => Invoice::with('customer')->latest('id')->limit(15)->get(),
        ]);
    }

    /**
     * Onboarding checklist for a new merchant; null once the company already issues in production.
     *
     * @return list<array{key: string, done: bool}>|null
     */
    private static function setupSteps(?Company $company): ?array
    {
        if ($company !== null && $company->isReadyToIssue() && $company->sunat_env === 'prod') {
            return null;
        }

        return [
            ['key' => 'company', 'done' => $company !== null],
            ['key' => 'credentials', 'done' => (bool) $company?->isReadyToIssue()],
            ['key' => 'test_invoice', 'done' => $company !== null && Invoice::withoutGlobalScopes()->where('company_id', $company->id)->exists()],
            ['key' => 'production', 'done' => $company?->sunat_env === 'prod'],
        ];
    }
}
