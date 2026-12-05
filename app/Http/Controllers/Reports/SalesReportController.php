<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BillingCore\Services\SalesReport;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalesReportController extends Controller
{
    public function show(Request $request): Response
    {
        $company = $this->adminCompany($request);
        $month = $this->month($request);

        return Inertia::render('Reports/Sales', [
            'summary' => SalesReport::forMonth($company, $month)->summary(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $report = SalesReport::forMonth($this->adminCompany($request), $this->month($request));

        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows accents correctly.
            fputcsv($out, SalesReport::HEADERS);
            foreach ($report->rows() as $row) {
                fputcsv($out, array_map(fn ($value) => match (true) {
                    is_float($value) => number_format($value, 2, '.', ''),
                    // Customer names come from users: neutralize spreadsheet formulas.
                    is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) === 1 => "'".$value,
                    default => $value,
                }, $row));
            }
            fclose($out);
        }, $report->filename(), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function adminCompany(Request $request): Company
    {
        $user = $request->user();
        abort_unless($user->role === 'admin', 403);

        return $user->company;
    }

    private function month(Request $request): string
    {
        $validated = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return $validated['month'] ?? now()->format('Y-m');
    }
}
