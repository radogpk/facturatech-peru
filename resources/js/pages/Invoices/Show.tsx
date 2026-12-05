import { FormErrors } from '@/components/FormErrors';
import { PaymentTermsSummary } from '@/components/PaymentTermsSummary';
import { ReceivablePanel, reminderWhatsappHref } from '@/components/ReceivablePanel';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatMoney, formatPen } from '@/lib/tax';
import { Invoice, ReceivableState } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useState } from 'react';

const docTitle: Record<string, string> = {
    '01': 'Factura Electrónica',
    '03': 'Boleta de Venta Electrónica',
    '07': 'Nota de Crédito Electrónica',
};

type CreditNoteRef = { id: number; series: string; number: number; total: number; reason_code: string; sunat_status: string };

type CreditableLine = { id: number; description: string; unit_code: string; quantity: number; remaining: number; unit_price: number };

type CreditBalance = { can_issue_full: boolean; can_issue_partial: boolean; lines: CreditableLine[] };

type Props = {
    invoice: Invoice;
    creditNotes?: CreditNoteRef[];
    creditBalance?: CreditBalance | null;
    receivable?: ReceivableState | null;
    paymentMethods?: Record<string, string>;
};

const REASON_DESC: Record<string, string> = {
    '01': 'ANULACION DE LA OPERACION',
    '02': 'ANULACION POR ERROR EN EL RUC',
    '03': 'CORRECCION POR ERROR EN LA DESCRIPCION',
    '06': 'DEVOLUCION TOTAL',
    '07': 'DEVOLUCION POR ITEM',
};

export default function InvoicesShow({ invoice, creditNotes = [], creditBalance = null, receivable = null, paymentMethods = {} }: Props) {
    const money = (amount: number | string | null | undefined) => formatMoney(amount, invoice.currency);
    const [phone, setPhone] = useState(invoice.customer?.phone ?? '');
    const [showCreditNoteForm, setShowCreditNoteForm] = useState(false);
    const [returnQty, setReturnQty] = useState<Record<number, string>>({});

    const initialReason = creditBalance?.can_issue_full === false ? '07' : '01';
    const creditForm = useForm<{ reason_code: string; reason_desc: string; items: { line_id: number; quantity: number }[] }>({
        reason_code: initialReason,
        reason_desc: REASON_DESC[initialReason],
        items: [],
    });

    const isPartial = creditForm.data.reason_code === '07';
    const partialTotal = (creditBalance?.lines ?? []).reduce(
        (sum, line) => sum + Math.min(Number(returnQty[line.id] || 0), line.remaining) * line.unit_price,
        0,
    );

    const changeReason = (code: string) => {
        creditForm.setData((data) => ({
            ...data,
            reason_code: code,
            reason_desc: Object.values(REASON_DESC).includes(data.reason_desc) ? REASON_DESC[code] : data.reason_desc,
        }));
    };

    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    const publicUrl = `${origin}/p/${invoice.public_token}`;
    const cleanDigits = phone.replace(/\D/g, '');
    const waPhone = cleanDigits.startsWith('51') && cleanDigits.length > 9 ? cleanDigits.slice(2) : cleanDigits;
    const whatsappHref = `https://wa.me/${waPhone ? `51${waPhone}` : ''}?text=${encodeURIComponent(publicUrl)}`;

    const isInFlight = ['pending_send', 'sending', 'pending_cdr_recovery', 'recovering_cdr'].includes(invoice.sunat_status);
    const canRetry = ['pending_send', 'pending_cdr_recovery'].includes(invoice.sunat_status);
    const canEmitCreditNote = ['accepted', 'accepted_with_obs'].includes(invoice.sunat_status) && invoice.doc_type !== '07';
    const cdrAvailable = ['accepted', 'accepted_with_obs'].includes(invoice.sunat_status) && Boolean(invoice.cdr_path);

    useEffect(() => {
        if (!isInFlight) {
            return;
        }
        let attempts = 0;
        const timer = window.setInterval(() => {
            attempts += 1;
            router.reload({ only: ['invoice'] });
            if (attempts >= 10) {
                window.clearInterval(timer);
            }
        }, 3000);

        return () => window.clearInterval(timer);
    }, [isInFlight, invoice.id]);

    const handleCreditNote = (e: FormEvent) => {
        e.preventDefault();
        creditForm.transform((data) => ({
            ...data,
            items: isPartial
                ? Object.entries(returnQty)
                      .map(([lineId, qty]) => ({ line_id: Number(lineId), quantity: Number(qty) }))
                      .filter((row) => row.quantity > 0)
                : [],
        }));
        creditForm.post(`/invoices/${invoice.id}/credit-notes`);
    };

    return (
        <AppLayout>
            <Head title={`${invoice.series}-${invoice.number}`} />
            <div className="mx-auto max-w-3xl space-y-5">
                <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl font-bold text-slate-900">
                                {docTitle[invoice.doc_type] ?? invoice.doc_type} {invoice.series}-{String(invoice.number).padStart(6, '0')}
                            </h1>
                            <SunatStatusBadge status={invoice.sunat_status} env={invoice.sunat_env} />
                        </div>
                        <p className="mt-1 text-xs text-slate-500">
                            Emitido el {invoice.issue_date} · Hash CPE: {invoice.hash_cpe}
                        </p>
                        {invoice.related_invoice && (
                            <p className="mt-1 text-xs text-slate-600">
                                Modifica a: {invoice.related_invoice.series}-{invoice.related_invoice.number} ({invoice.credit_note_reason_desc})
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {canRetry && (
                            <button
                                type="button"
                                onClick={() => router.post(`/invoices/${invoice.id}/retry`)}
                                className="rounded-lg bg-amber-600 px-3 py-2 text-xs font-semibold text-white hover:bg-amber-700"
                            >
                                Reintentar envío SUNAT
                            </button>
                        )}
                        <Link
                            href="/invoices"
                            className="rounded-lg border border-slate-300 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50"
                        >
                            Volver al listado
                        </Link>
                    </div>
                </div>

                {isInFlight && (
                    <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                        Enviando comprobante a SUNAT en segundo plano. Esta vista se actualiza automáticamente cuando llega el CDR.
                    </div>
                )}

                {invoice.sunat_message && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-700 shadow-xs">
                        <span className="font-semibold text-slate-900">Respuesta SUNAT:</span> {invoice.sunat_code ? `[${invoice.sunat_code}] ` : ''}
                        {invoice.sunat_message}
                    </div>
                )}

                <div className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                    <h2 className="text-sm font-semibold text-emerald-950">Entrega inmediata al cliente</h2>
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div className="flex-1">
                            <label className="mb-1 block text-xs font-medium text-emerald-900">Teléfono WhatsApp (Perú +51)</label>
                            <input
                                type="tel"
                                value={phone}
                                onChange={(e) => setPhone(e.target.value)}
                                placeholder="999888777"
                                className="w-full rounded-lg border border-emerald-300 bg-white px-3 py-2 text-sm"
                            />
                        </div>
                        <a
                            href={whatsappHref}
                            target="_blank"
                            rel="noreferrer"
                            className="inline-flex items-center justify-center rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700"
                        >
                            Enviar PDF por WhatsApp
                        </a>
                    </div>

                    <div className="flex flex-wrap gap-2 pt-1 text-xs">
                        <a
                            href={`/p/${invoice.public_token}/pdf`}
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-md bg-white px-3 py-1.5 font-medium text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50"
                        >
                            Descargar PDF A4
                        </a>
                        <a
                            href={`/p/${invoice.public_token}/pdf?format=ticket`}
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-md bg-white px-3 py-1.5 font-medium text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50"
                        >
                            Ticket 80 mm
                        </a>
                        <a
                            href={`/p/${invoice.public_token}/xml`}
                            className="rounded-md bg-white px-3 py-1.5 font-medium text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50"
                        >
                            Descargar XML firmado
                        </a>
                        {cdrAvailable && (
                            <a
                                href={`/p/${invoice.public_token}/cdr`}
                                className="rounded-md bg-white px-3 py-1.5 font-medium text-slate-800 ring-1 ring-slate-300 hover:bg-slate-50"
                            >
                                Descargar CDR SUNAT
                            </a>
                        )}
                        <a
                            href={`/p/${invoice.public_token}`}
                            target="_blank"
                            rel="noreferrer"
                            className="rounded-md bg-white px-3 py-1.5 font-medium text-blue-700 ring-1 ring-blue-200 hover:bg-blue-50"
                        >
                            Abrir portal público
                        </a>
                    </div>
                </div>

                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <div className="mb-3 text-sm">
                        <div className="font-semibold text-slate-900">
                            Cliente:{' '}
                            {invoice.customer ? (
                                <Link href={`/customers/${invoice.customer.id}`} className="hover:underline">
                                    {invoice.customer.name}
                                </Link>
                            ) : (
                                '—'
                            )}
                        </div>
                        <div className="text-xs text-slate-600">
                            Doc: {invoice.customer?.doc_number} · {invoice.customer?.address ?? 'Sin dirección'}
                        </div>
                    </div>

                    <PaymentTermsSummary
                        currency={invoice.currency}
                        exchangeRate={invoice.exchange_rate}
                        paymentMethod={invoice.payment_method}
                        installments={invoice.installments}
                    />

                    {invoice.operation_type === '1001' && (
                        <div className="mb-3 rounded-lg bg-indigo-50 p-3 text-xs text-indigo-900">
                            <strong>Detracción 12% Cód. {invoice.detraction_code ?? '020'}:</strong> {formatPen(invoice.detraction_amount ?? 0)} ·
                            Cuenta BN: {invoice.detraction_account ?? 'No configurada'}
                        </div>
                    )}

                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-slate-200 text-xs text-slate-500">
                            <tr>
                                <th className="py-2">Descripción</th>
                                <th className="py-2 text-right">Cant.</th>
                                <th className="py-2 text-right">P. Unit</th>
                                <th className="py-2 text-right">Total</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {(invoice.items ?? []).map((item, idx) => (
                                <tr key={item.id ?? idx}>
                                    <td className="py-2 pr-2">
                                        <div className="font-medium text-slate-800">{item.description}</div>
                                        <div className="text-xs text-slate-500">
                                            {item.unit_code} · IGV {item.igv_type}
                                        </div>
                                    </td>
                                    <td className="py-2 text-right">{item.quantity}</td>
                                    <td className="py-2 text-right">{money(item.unit_price)}</td>
                                    <td className="py-2 text-right font-medium">{money(item.line_total ?? 0)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>

                    <div className="mt-4 space-y-1 border-t border-slate-200 pt-3 text-sm">
                        <div className="flex justify-between text-slate-600">
                            <span>Subtotal</span>
                            <span>{money(invoice.subtotal)}</span>
                        </div>
                        <div className="flex justify-between text-slate-600">
                            <span>IGV</span>
                            <span>{money(invoice.igv)}</span>
                        </div>
                        <div className="flex justify-between text-base font-bold text-slate-900">
                            <span>Total</span>
                            <span>{money(invoice.total)}</span>
                        </div>
                    </div>
                </div>

                {creditNotes.length > 0 && (
                    <div className="space-y-2 rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-700 shadow-xs">
                        <span className="font-semibold text-slate-900">Notas de Crédito emitidas</span>
                        <ul className="space-y-1">
                            {creditNotes.map((note) => (
                                <li key={note.id} className="flex flex-wrap items-center justify-between gap-2">
                                    <Link href={`/invoices/${note.id}`} className="font-medium text-blue-700 underline">
                                        {note.series}-{String(note.number).padStart(6, '0')}
                                    </Link>
                                    <span className="flex items-center gap-2">
                                        <SunatStatusBadge status={note.sunat_status} />
                                        <span className="font-semibold text-slate-900">{money(note.total)}</span>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {receivable && (
                    <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-sm font-semibold text-slate-900">
                                Cobranza{' '}
                                {receivable.status === 'paid' ? (
                                    <span className="ml-1 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">Pagada</span>
                                ) : receivable.status === 'overdue' ? (
                                    <span className="ml-1 rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">
                                        Con cuotas vencidas
                                    </span>
                                ) : null}
                            </h2>
                            {receivable.status !== 'paid' && (
                                <a
                                    href={reminderWhatsappHref({
                                        phone,
                                        customerName: invoice.customer?.name,
                                        document: `${invoice.series}-${String(invoice.number).padStart(6, '0')}`,
                                        state: receivable,
                                        publicToken: invoice.public_token,
                                    })}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="rounded-md border border-emerald-300 px-3 py-1.5 text-xs font-semibold text-emerald-700 hover:bg-emerald-50"
                                >
                                    Recordar pago por WhatsApp
                                </a>
                            )}
                        </div>
                        <ReceivablePanel invoiceId={invoice.id} state={receivable} methods={paymentMethods} />
                    </div>
                )}

                {canEmitCreditNote && (creditBalance?.can_issue_full || creditBalance?.can_issue_partial) && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="flex items-center justify-between">
                            <span className="text-sm font-semibold text-slate-900">
                                {creditBalance.can_issue_full ? 'Nota de Crédito' : 'Devolver ítems pendientes'}
                            </span>
                            <button
                                type="button"
                                onClick={() => setShowCreditNoteForm((prev) => !prev)}
                                className="rounded-md border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50"
                            >
                                {showCreditNoteForm ? 'Cancelar' : 'Emitir Nota de Crédito'}
                            </button>
                        </div>

                        {showCreditNoteForm && (
                            <form onSubmit={handleCreditNote} className="mt-3 space-y-3 border-t border-slate-100 pt-3">
                                <FormErrors errors={creditForm.errors} />
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-600">Motivo SUNAT</label>
                                        <select
                                            value={creditForm.data.reason_code}
                                            onChange={(e) => changeReason(e.target.value)}
                                            className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                        >
                                            {creditBalance.can_issue_full && (
                                                <>
                                                    <option value="01">01 - Anulación de la operación</option>
                                                    <option value="02">02 - Anulación por error en el RUC</option>
                                                    <option value="03">03 - Corrección por error en descripción</option>
                                                    <option value="06">06 - Devolución total</option>
                                                </>
                                            )}
                                            <option value="07">07 - Devolución por ítem (parcial)</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-600">Sustento</label>
                                        <input
                                            type="text"
                                            value={creditForm.data.reason_desc}
                                            onChange={(e) => creditForm.setData('reason_desc', e.target.value)}
                                            className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                            required
                                        />
                                    </div>
                                </div>

                                {isPartial && (
                                    <div className="space-y-2">
                                        <p className="text-xs text-slate-600">Indica cuánto devuelve el cliente de cada ítem.</p>
                                        <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                                            {creditBalance.lines.map((line) => (
                                                <li key={line.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                                    <div className="min-w-0">
                                                        <div className="truncate text-slate-900">{line.description}</div>
                                                        <div className="text-xs text-slate-500">
                                                            {money(line.unit_price)} c/u · pendiente {line.remaining} de {line.quantity}
                                                        </div>
                                                    </div>
                                                    <input
                                                        type="number"
                                                        min={0}
                                                        max={line.remaining}
                                                        step="0.001"
                                                        disabled={line.remaining <= 0}
                                                        value={returnQty[line.id] ?? ''}
                                                        onChange={(e) => setReturnQty({ ...returnQty, [line.id]: e.target.value })}
                                                        aria-label={`Cantidad a devolver de ${line.description}`}
                                                        className="w-24 rounded-md border border-slate-300 px-2 py-1 text-right text-sm disabled:bg-slate-100"
                                                    />
                                                </li>
                                            ))}
                                        </ul>
                                        <p className="text-right text-sm font-semibold text-slate-900">Total a devolver: {money(partialTotal)}</p>
                                    </div>
                                )}

                                <button
                                    type="submit"
                                    disabled={creditForm.processing || (isPartial && partialTotal <= 0)}
                                    className="rounded-lg bg-red-600 px-4 py-2 text-xs font-semibold text-white hover:bg-red-700"
                                >
                                    Confirmar Nota de Crédito
                                </button>
                            </form>
                        )}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
