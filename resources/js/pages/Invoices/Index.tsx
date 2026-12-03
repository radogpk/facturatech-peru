import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { Invoice } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';

const docTypeLabel: Record<string, string> = {
    '01': 'Factura',
    '03': 'Boleta',
    '07': 'Nota Crédito',
};

type StatusFilter = 'all' | 'accepted' | 'queued' | 'attention';

const statusFilterOptions: Array<{ key: StatusFilter; label: string }> = [
    { key: 'all', label: 'Todos' },
    { key: 'accepted', label: 'Aceptados' },
    { key: 'queued', label: 'En cola SUNAT' },
    { key: 'attention', label: 'Requieren atención' },
];

export default function InvoicesIndex({ invoices }: { invoices: Invoice[] }) {
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<StatusFilter>('all');

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();
        return invoices.filter((inv) => {
            if (statusFilter === 'accepted' && !['accepted', 'accepted_with_obs'].includes(inv.sunat_status)) {
                return false;
            }
            if (
                statusFilter === 'queued' &&
                !['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'].includes(inv.sunat_status)
            ) {
                return false;
            }
            if (
                statusFilter === 'attention' &&
                !['rejected', 'failed_permanent', 'manual_review_needed', 'cdr_recovery_failed'].includes(inv.sunat_status)
            ) {
                return false;
            }
            if (!term) {
                return true;
            }
            return (
                `${inv.series}-${inv.number}`.toLowerCase().includes(term) ||
                (inv.customer?.name ?? '').toLowerCase().includes(term) ||
                (inv.customer?.doc_number ?? '').toLowerCase().includes(term)
            );
        });
    }, [invoices, search, statusFilter]);

    return (
        <AppLayout>
            <Head title="Comprobantes" />
            <div className="space-y-4">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Comprobantes Electrónicos</h1>
                        <p className="text-sm text-slate-600">Facturas, Boletas y Notas de Crédito emitidas</p>
                    </div>
                    <Link
                        href="/invoices/create"
                        className="rounded-lg bg-slate-900 px-4 py-2 text-center text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        + Nuevo Comprobante
                    </Link>
                </div>

                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Buscar por serie, número, cliente o RUC/DNI..."
                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm sm:max-w-sm"
                    />
                    <div className="flex flex-wrap gap-1.5">
                        {statusFilterOptions.map((opt) => (
                            <button
                                key={opt.key}
                                type="button"
                                onClick={() => setStatusFilter(opt.key)}
                                className={`rounded-full px-3 py-1 text-xs font-medium transition ${
                                    statusFilter === opt.key
                                        ? 'bg-slate-900 text-white'
                                        : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                                }`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>
                </div>

                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    {filtered.length === 0 ? (
                        <div className="p-6 text-center text-sm text-slate-500">No se encontraron comprobantes.</div>
                    ) : (
                        <div className="divide-y divide-slate-100">
                            {filtered.map((invoice) => (
                                <div
                                    key={invoice.id}
                                    className="flex flex-col gap-3 p-4 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Link
                                                href={`/invoices/${invoice.id}`}
                                                className="font-semibold text-slate-900 hover:underline"
                                            >
                                                {docTypeLabel[invoice.doc_type] ?? invoice.doc_type} {invoice.series}-
                                                {String(invoice.number).padStart(6, '0')}
                                            </Link>
                                            <SunatStatusBadge status={invoice.sunat_status} />
                                            {invoice.operation_type === '1001' && (
                                                <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">
                                                    Detracción 12%
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-xs text-slate-600">
                                            {invoice.customer?.name} ({invoice.customer?.doc_number}) ·{' '}
                                            {invoice.issue_date}
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between gap-4 sm:justify-end">
                                        <span className="text-sm font-bold text-slate-900">
                                            {formatPen(invoice.total)}
                                        </span>
                                        <Link
                                            href={`/invoices/${invoice.id}`}
                                            className="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                        >
                                            Ver / WhatsApp
                                        </Link>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
