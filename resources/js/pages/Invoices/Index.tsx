import { Pagination } from '@/components/Pagination';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatMoney } from '@/lib/tax';
import { Invoice, Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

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

type Props = {
    invoices: Paginated<Invoice>;
    filters: { q: string; status: StatusFilter };
};

export default function InvoicesIndex({ invoices, filters }: Props) {
    const [search, setSearch] = useState(filters.q);
    const firstRender = useRef(true);

    const reload = (params: { q?: string; status?: StatusFilter }) => {
        const next = { q: filters.q, status: filters.status, ...params };
        router.get(
            '/invoices',
            { ...(next.q ? { q: next.q } : {}), ...(next.status !== 'all' ? { status: next.status } : {}) },
            { preserveState: true, preserveScroll: true, replace: true, only: ['invoices', 'filters'] },
        );
    };

    // Searches in the database a moment after the user stops typing, not on every key.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timer = setTimeout(() => reload({ q: search.trim() }), 350);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const statusFilter = filters.status;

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
                                onClick={() => reload({ status: opt.key, q: search.trim() })}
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
                    {invoices.data.length === 0 ? (
                        <div className="p-6 text-center text-sm text-slate-500">No se encontraron comprobantes.</div>
                    ) : (
                        <div className="divide-y divide-slate-100">
                            {invoices.data.map((invoice) => (
                                <div
                                    key={invoice.id}
                                    className="flex flex-col gap-3 p-4 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <Link href={`/invoices/${invoice.id}`} className="font-semibold text-slate-900 hover:underline">
                                                {docTypeLabel[invoice.doc_type] ?? invoice.doc_type} {invoice.series}-
                                                {String(invoice.number).padStart(6, '0')}
                                            </Link>
                                            <SunatStatusBadge status={invoice.sunat_status} env={invoice.sunat_env} />
                                            {invoice.operation_type === '1001' && (
                                                <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">
                                                    Detracción 12%
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-xs text-slate-600">
                                            {invoice.customer?.name} ({invoice.customer?.doc_number}) · {invoice.issue_date}
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between gap-4 sm:justify-end">
                                        <span className="text-sm font-bold text-slate-900">{formatMoney(invoice.total, invoice.currency)}</span>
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

                <Pagination page={invoices} noun="comprobantes" />
            </div>
        </AppLayout>
    );
}
