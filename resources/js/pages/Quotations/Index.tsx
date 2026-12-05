import AppLayout from '@/layouts/AppLayout';
import { formatMoney } from '@/lib/tax';
import { Quotation } from '@/types';
import { Head, Link } from '@inertiajs/react';

const quotationStatusLabels: Record<string, { label: string; badge: string }> = {
    sent: { label: 'Enviada', badge: 'bg-blue-50 text-blue-700' },
    accepted: { label: 'Aceptada', badge: 'bg-indigo-50 text-indigo-700' },
    invoiced: { label: 'Facturada', badge: 'bg-emerald-100 text-emerald-800' },
};

export default function QuotationsIndex({ quotations }: { quotations: Quotation[] }) {
    return (
        <AppLayout>
            <Head title="Cotizaciones" />
            <div className="space-y-4">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Cotizaciones</h1>
                        <p className="text-sm text-slate-600">Propuestas comerciales convertibles a Factura o Boleta</p>
                    </div>
                    <Link
                        href="/quotations/create"
                        className="rounded-lg bg-slate-900 px-4 py-2 text-center text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        + Nueva Cotización
                    </Link>
                </div>

                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    {quotations.length === 0 ? (
                        <div className="p-6 text-center text-sm text-slate-500">No hay cotizaciones registradas.</div>
                    ) : (
                        <div className="divide-y divide-slate-100">
                            {quotations.map((quotation) => {
                                const statusMeta = quotationStatusLabels[quotation.status] ?? {
                                    label: quotation.status,
                                    badge: 'bg-slate-100 text-slate-700',
                                };
                                return (
                                    <div
                                        key={quotation.id}
                                        className="flex flex-col gap-3 p-4 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <div>
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold text-slate-900">{quotation.code}</span>
                                                <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${statusMeta.badge}`}>
                                                    {statusMeta.label}
                                                </span>
                                            </div>
                                            <div className="text-xs text-slate-600">
                                                {quotation.customer?.name} · Válida hasta: {quotation.valid_until}
                                            </div>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="mr-2 text-sm font-bold text-slate-900">
                                                {formatMoney(quotation.total, quotation.currency)}
                                            </span>
                                            <a
                                                href={`/q/${quotation.public_token}/pdf`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                            >
                                                PDF
                                            </a>
                                            {quotation.status !== 'invoiced' && (
                                                <Link
                                                    href={`/quotations/${quotation.id}/convert`}
                                                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
                                                >
                                                    Convertir a CPE
                                                </Link>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
