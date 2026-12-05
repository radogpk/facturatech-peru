import AppLayout from '@/layouts/AppLayout';
import { Head, Link } from '@inertiajs/react';

type Log = {
    id: number;
    action: string;
    description: string;
    actor: string;
    via_api: boolean;
    ip: string | null;
    subject_type: string | null;
    subject_id: number | null;
    created_at: string | null;
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

type Filter = 'all' | 'documents' | 'security' | 'integrations';

type Props = { logs: Paginated<Log>; filter: Filter };

const FILTERS: { key: Filter; label: string }[] = [
    { key: 'all', label: 'Todo' },
    { key: 'documents', label: 'Comprobantes' },
    { key: 'security', label: 'Accesos y empresa' },
    { key: 'integrations', label: 'Integraciones' },
];

const TONE: Record<string, string> = {
    'auth.failed': 'bg-red-500',
    'company.suspended': 'bg-red-500',
    'member.removed': 'bg-red-500',
    'api_token.revoked': 'bg-amber-500',
    'company.updated': 'bg-amber-500',
    'support.started': 'bg-violet-500',
    'auth.sessions_closed': 'bg-amber-500',
};

const formatDateTime = (value: string | null) => (value ? new Date(value).toLocaleString('es-PE', { dateStyle: 'medium', timeStyle: 'short' }) : '—');

export default function Activity({ logs, filter }: Props) {
    return (
        <AppLayout>
            <Head title="Actividad" />
            <div className="mx-auto max-w-4xl space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Actividad</h1>
                    <p className="text-sm text-slate-600">
                        Quién emitió, quién cambió el certificado o el usuario SOL, quién entró y desde dónde. Este registro no se puede editar ni
                        borrar.
                    </p>
                </div>

                <nav className="flex flex-wrap gap-2" aria-label="Filtrar actividad">
                    {FILTERS.map(({ key, label }) => (
                        <Link
                            key={key}
                            href={key === 'all' ? '/settings/activity' : `/settings/activity?filter=${key}`}
                            preserveScroll
                            aria-current={filter === key ? 'page' : undefined}
                            className={`rounded-full px-3 py-1.5 text-xs font-semibold ${
                                filter === key ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                            {label}
                        </Link>
                    ))}
                </nav>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    {logs.data.length === 0 ? (
                        <p className="p-6 text-center text-sm text-slate-500">Todavía no hay actividad registrada.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {logs.data.map((log) => (
                                <li key={log.id} className="flex gap-3 px-4 py-3 text-sm">
                                    <span
                                        className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${TONE[log.action] ?? 'bg-slate-300'}`}
                                        aria-hidden="true"
                                    />
                                    <div className="min-w-0 flex-1">
                                        <div className="text-slate-900">
                                            {log.subject_type === 'Invoice' && log.subject_id ? (
                                                <Link href={`/invoices/${log.subject_id}`} className="hover:underline">
                                                    {log.description}
                                                </Link>
                                            ) : (
                                                log.description
                                            )}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            {log.actor}
                                            {log.via_api && ' · vía API'}
                                            {log.ip && ` · IP ${log.ip}`}
                                        </div>
                                    </div>
                                    <time className="shrink-0 text-xs text-slate-500" dateTime={log.created_at ?? undefined}>
                                        {formatDateTime(log.created_at)}
                                    </time>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {logs.last_page > 1 && (
                    <div className="flex items-center justify-between text-sm">
                        {logs.prev_page_url ? (
                            <Link href={logs.prev_page_url} preserveScroll className="font-medium text-blue-700 hover:underline">
                                ← Más recientes
                            </Link>
                        ) : (
                            <span />
                        )}
                        <span className="text-slate-500">
                            Página {logs.current_page} de {logs.last_page}
                        </span>
                        {logs.next_page_url ? (
                            <Link href={logs.next_page_url} preserveScroll className="font-medium text-blue-700 hover:underline">
                                Anteriores →
                            </Link>
                        ) : (
                            <span />
                        )}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
