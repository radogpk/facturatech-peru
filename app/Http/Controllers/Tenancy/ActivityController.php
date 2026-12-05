<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The company's audit log, for its admins: who issued, changed credentials, invited or removed people. */
class ActivityController extends Controller
{
    /** Filter key => action prefixes. */
    public const FILTERS = [
        'documents' => ['invoice.', 'credit_note.'],
        'security' => ['auth.', 'company.', 'member.', 'support.'],
        'integrations' => ['api_token.', 'webhook.'],
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->role === 'admin', 403);

        $filter = $request->string('filter')->toString();
        $prefixes = self::FILTERS[$filter] ?? null;

        $logs = AuditLog::query()
            ->where('company_id', $user->company_id)
            ->when($prefixes, fn ($query) => $query->where(function ($q) use ($prefixes) {
                foreach ($prefixes as $prefix) {
                    $q->orWhere('action', 'like', $prefix.'%');
                }
            }))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'actor' => $log->actor,
                'via_api' => $log->api_token_id !== null,
                'ip' => $log->ip,
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'created_at' => $log->created_at?->toIso8601String(),
            ]);

        return Inertia::render('settings/Activity', [
            'logs' => $logs,
            'filter' => $prefixes ? $filter : 'all',
        ]);
    }
}
