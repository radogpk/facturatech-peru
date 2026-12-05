import { ReceivablePanel, reminderWhatsappHref } from '@/components/ReceivablePanel';
import AppLayout from '@/layouts/AppLayout';
import { formatMoney } from '@/lib/tax';
import { ReceivableState } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';

type Row = {
    id: number;
    series: string;
    number: number;
    issue_date: string;
    currency: string;
    total: number;
    public_token: string;
    customer: { name: string; doc_number: string; phone: string | null } | null;
    receivable: ReceivableState;
};

type Props = {
    rows: Row[];
    summary: { currency: string; outstanding: number; overdue: number; due_week: number; count: number }[];
    collectedThisMonth: Record<string, number>;
    filter: 'all' | 'overdue';
    paymentMethods: Record<string, string>;
    overdueCount: number;
};

const formatDate = (iso: string) => iso.split('-').reverse().join('/');

function DueLabel({ state }: { state: ReceivableState }) {
    const days = state.days_to_next_due;
    if (state.overdue > 0) {
        return <span className="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">Vencida</span>;
    }
    if (days === null) {
        return null;
    }
    const text = days === 0 ? 'Vence hoy' : days === 1 ? 'Vence mañana' : `Vence en ${days} días`;
    return (
        <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${days <= 7 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700'}`}>
            {text}
        </span>
    );
}

export default function ReceivablesIndex({ rows, summary, collectedThisMonth, filter, paymentMethods, overdueCount }: Props) {
    const [open, setOpen] = useState<number | null>(null);
    const collected = Object.entries(collectedThisMonth);

    return (
        <AppLayout>
            <Head title="Por cobrar" />
            <div className="space-y-4">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Por cobrar</h1>
                    <p className="text-sm text-slate-600">Facturas al crédito con saldo pendiente, ordenadas por la próxima cuota.</p>
                </div>

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">Total por cobrar</div>
                        <div className="mt-2 space-y-0.5 text-xl font-bold text-slate-900">
                            {summary.length === 0
                                ? formatMoney(0, 'PEN')
                                : summary.map((s) => <div key={s.currency}>{formatMoney(s.outstanding, s.currency)}</div>)}
                        </div>
                    </div>
                    <div className={`rounded-xl border bg-white p-4 shadow-xs ${overdueCount > 0 ? 'border-red-300' : 'border-slate-200'}`}>
                        <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">Vencido</div>
                        <div className="mt-2 space-y-0.5 text-xl font-bold text-red-700">
                            {summary.some((s) => s.overdue > 0) ? (
                                summary.filter((s) => s.overdue > 0).map((s) => <div key={s.currency}>{formatMoney(s.overdue, s.currency)}</div>)
                            ) : (
                                <span className="text-slate-900">{formatMoney(0, 'PEN')}</span>
                            )}
                        </div>
                        <div className="mt-1 text-xs text-slate-500">{overdueCount} facturas</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">Vence en 7 días</div>
                        <div className="mt-2 space-y-0.5 text-xl font-bold text-slate-900">
                            {summary.some((s) => s.due_week > 0)
                                ? summary.filter((s) => s.due_week > 0).map((s) => <div key={s.currency}>{formatMoney(s.due_week, s.currency)}</div>)
                                : formatMoney(0, 'PEN')}
                        </div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">Cobrado este mes</div>
                        <div className="mt-2 space-y-0.5 text-xl font-bold text-emerald-700">
                            {collected.length === 0
                                ? formatMoney(0, 'PEN')
                                : collected.map(([currency, amount]) => <div key={currency}>{formatMoney(amount, currency)}</div>)}
                        </div>
                    </div>
                </div>

                <nav className="flex gap-1.5" aria-label="Filtrar">
                    {(
                        [
                            ['all', 'Todas'],
                            ['overdue', `Vencidas (${overdueCount})`],
                        ] as const
                    ).map(([key, label]) => (
                        <Link
                            key={key}
                            href={key === 'all' ? '/receivables' : '/receivables?filter=overdue'}
                            preserveScroll
                            className={`rounded-full px-3 py-1 text-xs font-medium ${
                                filter === key ? 'bg-slate-900 text-white' : 'border border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                            }`}
                        >
                            {label}
                        </Link>
                    ))}
                </nav>

                <section className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    {rows.length === 0 ? (
                        <p className="p-6 text-center text-sm text-slate-500">
                            {filter === 'overdue' ? 'No hay facturas vencidas.' : 'No hay facturas al crédito pendientes de cobro.'}
                        </p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {rows.map((row) => {
                                const document = `${row.series}-${String(row.number).padStart(6, '0')}`;
                                return (
                                    <li key={row.id} className="space-y-3 p-4">
                                        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div className="min-w-0 space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span className="font-semibold text-slate-900">{row.customer?.name}</span>
                                                    <DueLabel state={row.receivable} />
                                                </div>
                                                <div className="text-xs text-slate-600">
                                                    <Link href={`/invoices/${row.id}`} className="font-medium hover:underline">
                                                        Factura {document}
                                                    </Link>{' '}
                                                    · emitida {formatDate(row.issue_date)} · total {formatMoney(row.total, row.currency)}
                                                    {row.receivable.next_due_date && (
                                                        <>
                                                            {' '}
                                                            · próxima cuota {formatMoney(row.receivable.next_due_amount, row.currency)} el{' '}
                                                            {formatDate(row.receivable.next_due_date)}
                                                        </>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="flex shrink-0 items-center gap-3">
                                                <span className="text-sm font-bold text-slate-900">
                                                    {formatMoney(row.receivable.outstanding, row.currency)}
                                                </span>
                                                <a
                                                    href={reminderWhatsappHref({
                                                        phone: row.customer?.phone,
                                                        customerName: row.customer?.name,
                                                        document,
                                                        state: row.receivable,
                                                        publicToken: row.public_token,
                                                    })}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="rounded-md border border-emerald-300 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                                                >
                                                    Recordar por WhatsApp
                                                </a>
                                                <button
                                                    type="button"
                                                    onClick={() => setOpen(open === row.id ? null : row.id)}
                                                    aria-expanded={open === row.id}
                                                    className="rounded-md bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white hover:bg-slate-800"
                                                >
                                                    Cobrar
                                                </button>
                                            </div>
                                        </div>
                                        {open === row.id && (
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3">
                                                <ReceivablePanel invoiceId={row.id} state={row.receivable} methods={paymentMethods} />
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
