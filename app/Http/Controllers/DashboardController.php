<?php

namespace App\Http\Controllers;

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
            'plan' => $company->monthly_quota ? ['used' => $company->monthlyUsage(), 'quota' => $company->monthly_quota] : null,
            'recentInvoices' => Invoice::with('customer')->latest('id')->limit(15)->get(),
        ]);
    }
}
