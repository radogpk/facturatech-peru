import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { Head, router } from '@inertiajs/react';

type TypeSummary = { count: number; subtotal: number; igv: number; total: number };

type Props = {
    summary: {
        month: string;
        facturas: TypeSummary;
        boletas: TypeSummary;
        credit_notes: TypeSummary;
        net: { subtotal: number; igv: number; total: number };
        not_valid_count: number;
    };
};

function Row({ label, data, negative = false }: { label: string; data: TypeSummary; negative?: boolean }) {
    const sign = negative ? -1 : 1;

    return (
        <tr className="border-t border-slate-100">
            <td className="py-2 pr-3 text-slate-900">{label}</td>
            <td className="py-2 pr-3 text-right text-slate-700">{data.count}</td>
            <td className="py-2 pr-3 text-right text-slate-700">{formatPen(sign * data.subtotal)}</td>
            <td className="py-2 pr-3 text-right text-slate-700">{formatPen(sign * data.igv)}</td>
            <td className="py-2 text-right font-medium text-slate-900">{formatPen(sign * data.total)}</td>
        </tr>
    );
}

export default function SalesReport({ summary }: Props) {
    const changeMonth = (month: string) => {
        if (/^\d{4}-\d{2}$/.test(month)) {
            router.get('/reports/sales', { month }, { preserveState: true, replace: true });
        }
    };

    return (
        <AppLayout>
            <Head title="Reporte de ventas" />
            <div className="mx-auto max-w-3xl space-y-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Reporte de ventas</h1>
                        <p className="text-sm text-slate-600">Resumen del mes y archivo para tu contador.</p>
                    </div>
                    <div className="flex items-end gap-2">
                        <div>
                            <label htmlFor="month" className="mb-1 block text-xs font-medium text-slate-700">
                                Mes
                            </label>
                            <input
                                id="month"
                                type="month"
                                value={summary.month}
                                onChange={(e) => changeMonth(e.target.value)}
                                className="rounded-md border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <a
                            href={`/reports/sales/export?month=${summary.month}`}
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Descargar Excel (CSV)
                        </a>
                    </div>
                </div>

                <section className="rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Comprobantes válidos ante SUNAT</h2>
                    <div className="mt-3 overflow-x-auto">
                        <table className="w-full min-w-[480px] text-sm">
                            <thead>
                                <tr className="text-xs text-slate-500">
                                    <th className="pb-2 text-left font-medium">Tipo</th>
                                    <th className="pb-2 text-right font-medium">Cantidad</th>
                                    <th className="pb-2 text-right font-medium">Valor venta</th>
                                    <th className="pb-2 text-right font-medium">IGV</th>
                                    <th className="pb-2 text-right font-medium">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <Row label="Facturas" data={summary.facturas} />
                                <Row label="Boletas" data={summary.boletas} />
                                <Row label="Notas de crédito" data={summary.credit_notes} negative />
                                <tr className="border-t-2 border-slate-300">
                                    <td className="py-2 pr-3 font-semibold text-slate-900">Neto del mes</td>
                                    <td />
                                    <td className="py-2 pr-3 text-right font-semibold text-slate-900">{formatPen(summary.net.subtotal)}</td>
                                    <td className="py-2 pr-3 text-right font-semibold text-slate-900">{formatPen(summary.net.igv)}</td>
                                    <td className="py-2 text-right font-bold text-slate-900">{formatPen(summary.net.total)}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    {summary.not_valid_count > 0 && (
                        <p className="mt-3 rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-900">
                            {summary.not_valid_count} comprobante(s) del mes no están aceptados por SUNAT (pendientes, rechazados o vencidos). No
                            suman aquí, pero aparecen en el archivo con su estado.
                        </p>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
