import { CustomerForm } from '@/components/CustomerForm';
import { Pagination } from '@/components/Pagination';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatMoney, formatPen } from '@/lib/tax';
import { Customer, Paginated, ReceivableState } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';

type DocumentRow = {
    id: number;
    doc_type: string;
    series: string;
    number: number;
    issue_date: string;
    currency: string;
    total: number;
    sunat_status: string;
    sunat_env: string;
    payment_method: string;
    settled_at: string | null;
};

type Props = {
    customer: Customer;
    identityLocked: boolean;
    stats: { billed: number; documents: number; last_purchase: string | null };
    debts: { id: number; series: string; number: number; currency: string; receivable: ReceivableState }[];
    debtTotals: { currency: string; outstanding: number; overdue: number }[];
    documents: Paginated<DocumentRow>;
    serviceOrders: {
        id: number;
        code: string;
        device_type: string;
        brand_model: string;
        serial_number: string | null;
        status: string;
        received_at: string | null;
        delivered_at: string | null;
    }[];
};

const docLabel: Record<string, string> = { '6': 'RUC', '1': 'DNI', '4': 'C.E.', '7': 'Pasaporte', '0': 'Sin documento' };
const docTypeLabel: Record<string, string> = { '01': 'Factura', '03': 'Boleta', '07': 'Nota de crédito' };
const orderStatus: Record<string, string> = {
    received: 'Recibido',
    diagnosing: 'En diagnóstico',
    waiting_parts: 'Esperando repuestos',
    ready: 'Listo',
    delivered: 'Entregado',
    cancelled: 'Cancelado',
};
const formatDate = (iso: string | null) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—');

function whatsappHref(phone: string) {
    const digits = phone.replace(/\D/g, '');
    return `https://wa.me/${digits.length === 9 ? `51${digits}` : digits}`;
}

export default function CustomerShow({ customer, identityLocked, stats, debts, debtTotals, documents, serviceOrders }: Props) {
    const [editing, setEditing] = useState(false);

    return (
        <AppLayout>
            <Head title={customer.name} />
            <div className="space-y-5">
                <Link href="/customers" className="text-sm font-medium text-blue-700 hover:underline">
                    ← Clientes
                </Link>

                <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="text-xl font-bold text-slate-900">{customer.name}</h1>
                        <p className="text-sm text-slate-600">
                            {docLabel[customer.doc_type] ?? 'Doc.'} {customer.doc_number}
                            {customer.address && <span> · {customer.address}</span>}
                        </p>
                        <p className="mt-1 text-sm text-slate-600">
                            {customer.phone && (
                                <a
                                    href={whatsappHref(customer.phone)}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="mr-3 text-green-700 hover:underline"
                                >
                                    WhatsApp {customer.phone}
                                </a>
                            )}
                            {customer.email && (
                                <a href={`mailto:${customer.email}`} className="text-blue-700 hover:underline">
                                    {customer.email}
                                </a>
                            )}
                        </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap gap-2">
                        <Link
                            href={`/invoices/create?customer=${customer.id}`}
                            className="rounded-lg bg-slate-900 px-3 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Emitir comprobante
                        </Link>
                        <button
                            type="button"
                            onClick={() => setEditing((value) => !value)}
                            className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                        >
                            {editing ? 'Cerrar edición' : 'Editar datos'}
                        </button>
                    </div>
                </div>

                {editing && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <h2 className="mb-3 text-sm font-semibold text-slate-900">Editar cliente</h2>
                        <CustomerForm customer={customer} identityLocked={identityLocked} onDone={() => setEditing(false)} />
                    </div>
                )}

                <div className="grid gap-3 sm:grid-cols-3">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs text-slate-500">Total comprado (neto de notas de crédito)</div>
                        <div className="mt-1 text-lg font-bold text-slate-900">{formatPen(stats.billed)}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs text-slate-500">Comprobantes</div>
                        <div className="mt-1 text-lg font-bold text-slate-900">{stats.documents}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="text-xs text-slate-500">Última compra</div>
                        <div className="mt-1 text-lg font-bold text-slate-900">{formatDate(stats.last_purchase)}</div>
                    </div>
                </div>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 p-4">
                        <h2 className="text-sm font-semibold text-slate-900">Deuda pendiente</h2>
                        <div className="flex flex-wrap gap-3 text-sm">
                            {debtTotals.length === 0 ? (
                                <span className="text-green-700">Al día: no debe nada.</span>
                            ) : (
                                debtTotals.map((total) => (
                                    <span key={total.currency} className="font-semibold text-slate-900">
                                        {formatMoney(total.outstanding, total.currency)}
                                        {total.overdue > 0 && (
                                            <span className="ml-1 font-medium text-red-700">
                                                ({formatMoney(total.overdue, total.currency)} vencido)
                                            </span>
                                        )}
                                    </span>
                                ))
                            )}
                        </div>
                    </div>
                    {debts.length > 0 && (
                        <ul className="divide-y divide-slate-100">
                            {debts.map((debt) => (
                                <li key={debt.id}>
                                    <Link
                                        href={`/invoices/${debt.id}`}
                                        className="flex items-center justify-between gap-3 px-4 py-3 text-sm hover:bg-slate-50"
                                    >
                                        <span className="font-medium text-slate-900">
                                            {debt.series}-{debt.number}
                                        </span>
                                        <span className="text-slate-600">
                                            {debt.receivable.next_due_date && <>Próxima cuota {formatDate(debt.receivable.next_due_date)} · </>}
                                            <span
                                                className={
                                                    debt.receivable.overdue > 0 ? 'font-semibold text-red-700' : 'font-semibold text-slate-900'
                                                }
                                            >
                                                Debe {formatMoney(debt.receivable.outstanding, debt.currency)}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <h2 className="border-b border-slate-100 p-4 text-sm font-semibold text-slate-900">Comprobantes</h2>
                    {documents.data.length === 0 ? (
                        <p className="p-4 text-sm text-slate-500">Aún no le emitiste comprobantes.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {documents.data.map((doc) => (
                                <li key={doc.id}>
                                    <Link
                                        href={`/invoices/${doc.id}`}
                                        className="flex flex-col gap-1 px-4 py-3 text-sm hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <span>
                                            <span className="font-medium text-slate-900">
                                                {docTypeLabel[doc.doc_type] ?? doc.doc_type} {doc.series}-{doc.number}
                                            </span>
                                            <span className="ml-2 text-slate-500">{formatDate(doc.issue_date)}</span>
                                            {doc.payment_method === 'credito' && (
                                                <span className="ml-2 text-xs text-slate-500">{doc.settled_at ? 'Crédito · pagado' : 'Crédito'}</span>
                                            )}
                                        </span>
                                        <span className="flex items-center gap-2">
                                            <span className="font-semibold text-slate-900">{formatMoney(doc.total, doc.currency)}</span>
                                            <SunatStatusBadge status={doc.sunat_status} env={doc.sunat_env} />
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                    <div className="p-3">
                        <Pagination page={documents} noun="comprobantes" />
                    </div>
                </section>

                {serviceOrders.length > 0 && (
                    <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                        <h2 className="border-b border-slate-100 p-4 text-sm font-semibold text-slate-900">Equipos en servicio técnico</h2>
                        <ul className="divide-y divide-slate-100">
                            {serviceOrders.map((order) => (
                                <li key={order.id} className="flex flex-col gap-1 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                                    <span>
                                        <span className="font-medium text-slate-900">{order.code}</span>
                                        <span className="ml-2 text-slate-600">
                                            {order.device_type} {order.brand_model}
                                            {order.serial_number && ` · S/N ${order.serial_number}`}
                                        </span>
                                    </span>
                                    <span className="text-xs text-slate-500">
                                        {orderStatus[order.status] ?? order.status} · recibido {formatDate(order.received_at)}
                                        {order.delivered_at && ` · entregado ${formatDate(order.delivered_at)}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                        <div className="p-3 text-right">
                            <Link href="/service-orders" className="text-sm font-medium text-blue-700 hover:underline">
                                Ver órdenes de servicio →
                            </Link>
                        </div>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
