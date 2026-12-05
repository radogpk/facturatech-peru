import { PaymentTermsSummary } from '@/components/PaymentTermsSummary';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import { formatMoney, formatPen } from '@/lib/tax';
import { Installment } from '@/types';
import { Head } from '@inertiajs/react';

interface PublicInvoiceProps {
    invoice: {
        id: number;
        doc_type: string;
        series: string;
        number: number;
        issue_date: string | null;
        issued_at: string | null;
        currency: string;
        operation_type: string;
        detraction_code: string | null;
        detraction_percent: number | null;
        detraction_amount: number | null;
        detraction_account: string | null;
        credit_note_reason_code: string | null;
        credit_note_reason_desc: string | null;
        subtotal: number;
        igv: number;
        total: number;
        hash_cpe: string;
        sunat_status: string;
        sunat_env: 'beta' | 'prod';
        exchange_rate: number | null;
        payment_method: 'contado' | 'credito';
        installments: Installment[] | null;
        sunat_code: string | null;
        sunat_message: string | null;
        public_token: string;
        company: {
            ruc: string;
            razon_social: string;
            nombre_comercial: string | null;
            direccion: string;
        };
        customer: {
            doc_type: string;
            doc_number: string;
            name: string;
            address: string | null;
        };
        related_invoice: {
            doc_type: string;
            series: string;
            number: number;
        } | null;
        items: Array<{
            id: number;
            unit_code: string;
            description: string;
            quantity: number;
            unit_value: number;
            unit_price: number;
            igv_type: string;
            igv_amount: number;
            line_total: number;
        }>;
    };
    cdrReady: boolean;
}

const docLabels: Record<string, string> = {
    '01': 'Factura Electrónica',
    '03': 'Boleta de Venta Electrónica',
    '07': 'Nota de Crédito Electrónica',
};

export default function PublicInvoiceView({ invoice, cdrReady }: PublicInvoiceProps) {
    const money = (amount: number | string | null | undefined) => formatMoney(amount, invoice.currency);
    return (
        <div className="min-h-screen bg-slate-100 p-4 sm:p-8">
            <Head title={`${invoice.series}-${invoice.number}`} />

            <div className="mx-auto max-w-2xl space-y-4 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-7">
                <div className="flex flex-col gap-3 border-b border-slate-200 pb-4 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <div className="text-lg font-bold text-slate-900">{invoice.company.nombre_comercial || invoice.company.razon_social}</div>
                        <div className="text-xs text-slate-600">{invoice.company.razon_social}</div>
                        <div className="text-xs text-slate-600">RUC: {invoice.company.ruc}</div>
                        <div className="text-xs text-slate-500">{invoice.company.direccion}</div>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-left sm:text-right">
                        <div className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                            {docLabels[invoice.doc_type] ?? 'Comprobante'}
                        </div>
                        <div className="text-lg font-bold text-slate-900">
                            {invoice.series}-{String(invoice.number).padStart(6, '0')}
                        </div>
                        <div className="mt-1">
                            <SunatStatusBadge status={invoice.sunat_status} env={invoice.sunat_env} />
                        </div>
                    </div>
                </div>

                <div className="grid gap-2 text-sm sm:grid-cols-2">
                    <div>
                        <span className="text-xs font-medium text-slate-500">Cliente</span>
                        <div className="font-semibold text-slate-900">{invoice.customer.name}</div>
                        <div className="text-xs text-slate-600">Doc: {invoice.customer.doc_number}</div>
                        {invoice.customer.address && <div className="text-xs text-slate-500">{invoice.customer.address}</div>}
                    </div>
                    <div className="sm:text-right">
                        <span className="text-xs font-medium text-slate-500">Fecha de emisión</span>
                        <div className="font-medium text-slate-900">{invoice.issue_date}</div>
                        {invoice.related_invoice && (
                            <div className="mt-1 text-xs text-slate-600">
                                Ref: {invoice.related_invoice.series}-{invoice.related_invoice.number}
                            </div>
                        )}
                    </div>
                </div>

                <PaymentTermsSummary
                    currency={invoice.currency}
                    exchangeRate={invoice.exchange_rate}
                    paymentMethod={invoice.payment_method}
                    installments={invoice.installments}
                />

                {invoice.operation_type === '1001' && (
                    <div className="rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-xs text-indigo-900">
                        <strong>Operación sujeta a detracción ({invoice.detraction_percent ?? 12}%):</strong> Cód. {invoice.detraction_code ?? '020'}{' '}
                        · Monto: {formatPen(invoice.detraction_amount ?? 0)} · Cta. BN: {invoice.detraction_account ?? '-'}
                    </div>
                )}

                <div className="overflow-x-auto">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-slate-200 text-xs text-slate-500">
                            <tr>
                                <th className="py-2">Descripción</th>
                                <th className="py-2 text-right">Cant.</th>
                                <th className="py-2 text-right">P. Unit</th>
                                <th className="py-2 text-right">Importe</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {invoice.items.map((item) => (
                                <tr key={item.id}>
                                    <td className="py-2 pr-2">
                                        <div className="font-medium text-slate-800">{item.description}</div>
                                        <div className="text-xs text-slate-500">{item.unit_code}</div>
                                    </td>
                                    <td className="py-2 text-right">{item.quantity}</td>
                                    <td className="py-2 text-right">{money(item.unit_price)}</td>
                                    <td className="py-2 text-right font-medium">{money(item.line_total)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="space-y-1 border-t border-slate-200 pt-3 text-sm">
                    <div className="flex justify-between text-slate-600">
                        <span>Subtotal</span>
                        <span>{money(invoice.subtotal)}</span>
                    </div>
                    <div className="flex justify-between text-slate-600">
                        <span>IGV</span>
                        <span>{money(invoice.igv)}</span>
                    </div>
                    <div className="flex justify-between text-base font-bold text-slate-900">
                        <span>Total ({invoice.currency})</span>
                        <span>{money(invoice.total)}</span>
                    </div>
                </div>

                <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-4">
                    <a
                        href={`/p/${invoice.public_token}/pdf`}
                        target="_blank"
                        rel="noreferrer"
                        className="rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold text-white hover:bg-slate-800"
                    >
                        Descargar PDF A4
                    </a>
                    <a
                        href={`/p/${invoice.public_token}/pdf?format=ticket`}
                        target="_blank"
                        rel="noreferrer"
                        className="rounded-lg bg-white px-4 py-2 text-xs font-semibold text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50"
                    >
                        Ticket 80 mm
                    </a>
                    <a
                        href={`/p/${invoice.public_token}/xml`}
                        className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-medium text-slate-800 hover:bg-slate-50"
                    >
                        Descargar XML
                    </a>
                    {cdrReady ? (
                        <a
                            href={`/p/${invoice.public_token}/cdr`}
                            className="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-2 text-xs font-semibold text-emerald-800 hover:bg-emerald-100"
                        >
                            Descargar CDR SUNAT
                        </a>
                    ) : (
                        <span className="rounded-lg border border-slate-200 bg-slate-50 px-4 py-2 text-xs text-slate-500">
                            CDR en proceso ante SUNAT
                        </span>
                    )}
                </div>

                <div className="text-[11px] text-slate-400">Hash CPE: {invoice.hash_cpe}</div>
            </div>
        </div>
    );
}
