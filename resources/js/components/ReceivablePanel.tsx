import { FormErrors } from '@/components/FormErrors';
import { formatMoney } from '@/lib/tax';
import { ReceivableState, SharedData } from '@/types';
import { router, useForm, usePage } from '@inertiajs/react';
import { FormEvent } from 'react';

const formatDate = (iso: string) => iso.split('-').reverse().join('/');

const todayIso = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

const INSTALLMENT_STYLE: Record<ReceivableState['installments'][number]['status'], { label: string; className: string }> = {
    paid: { label: 'Pagada', className: 'bg-emerald-50 text-emerald-700' },
    partial: { label: 'Pago parcial', className: 'bg-sky-50 text-sky-700' },
    pending: { label: 'Pendiente', className: 'bg-slate-100 text-slate-700' },
    overdue: { label: 'Vencida', className: 'bg-red-100 text-red-800' },
};

type Props = { invoiceId: number; state: ReceivableState; methods: Record<string, string> };

/** Installments of a credit factura, the payments received and the form to record a new one. */
export function ReceivablePanel({ invoiceId, state, methods }: Props) {
    const isAdmin = usePage<SharedData>().props.auth?.user?.role === 'admin';
    const form = useForm({
        amount: state.next_due_amount > 0 ? state.next_due_amount.toFixed(2) : state.outstanding.toFixed(2),
        paid_at: todayIso(),
        method: 'transferencia',
        reference: '',
    });
    const money = (amount: number) => formatMoney(amount, state.currency);
    const field = 'w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/invoices/${invoiceId}/payments`, { preserveScroll: true, onSuccess: () => form.reset('reference') });
    };

    const remove = (payment: ReceivableState['payments'][number]) => {
        if (window.confirm(`¿Anular el cobro de ${money(payment.amount)} del ${formatDate(payment.paid_at)}?`)) {
            router.delete(`/invoices/${invoiceId}/payments/${payment.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap gap-x-5 gap-y-1 text-sm">
                <span>
                    Saldo: <strong className="text-slate-900">{money(state.outstanding)}</strong>
                </span>
                {state.overdue > 0 && (
                    <span className="text-red-700">
                        Vencido: <strong>{money(state.overdue)}</strong>
                    </span>
                )}
                <span className="text-slate-600">Cobrado: {money(state.paid)}</span>
                {state.credited > 0 && <span className="text-slate-600">Notas de crédito: {money(state.credited)}</span>}
            </div>

            <table className="w-full max-w-lg text-left text-xs">
                <thead>
                    <tr className="text-slate-500">
                        <th className="py-1 font-medium">Cuota</th>
                        <th className="py-1 font-medium">Vence</th>
                        <th className="py-1 text-right font-medium">Monto</th>
                        <th className="py-1 text-right font-medium">Pendiente</th>
                        <th className="py-1 pl-3 font-medium">Estado</th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {state.installments.map((row) => (
                        <tr key={row.number}>
                            <td className="py-1.5">{row.number}</td>
                            <td className="py-1.5">{formatDate(row.due_date)}</td>
                            <td className="py-1.5 text-right">{money(row.amount)}</td>
                            <td className="py-1.5 text-right font-medium text-slate-900">{money(row.pending)}</td>
                            <td className="py-1.5 pl-3">
                                <span className={`rounded-full px-2 py-0.5 font-medium ${INSTALLMENT_STYLE[row.status].className}`}>
                                    {INSTALLMENT_STYLE[row.status].label}
                                </span>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>

            {state.status !== 'paid' && (
                <form onSubmit={submit} className="grid gap-2 sm:grid-cols-5 sm:items-end">
                    <label className="text-xs font-medium text-slate-700">
                        Monto cobrado
                        <input
                            type="number"
                            min="0.01"
                            step="0.01"
                            max={state.outstanding}
                            value={form.data.amount}
                            onChange={(e) => form.setData('amount', e.target.value)}
                            className={field}
                            required
                        />
                    </label>
                    <label className="text-xs font-medium text-slate-700">
                        Fecha
                        <input
                            type="date"
                            max={todayIso()}
                            value={form.data.paid_at}
                            onChange={(e) => form.setData('paid_at', e.target.value)}
                            className={field}
                            required
                        />
                    </label>
                    <label className="text-xs font-medium text-slate-700">
                        Medio
                        <select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)} className={field}>
                            {Object.entries(methods).map(([key, label]) => (
                                <option key={key} value={key}>
                                    {label}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="text-xs font-medium text-slate-700">
                        N.º operación
                        <input
                            type="text"
                            maxLength={100}
                            value={form.data.reference}
                            onChange={(e) => form.setData('reference', e.target.value)}
                            className={field}
                            placeholder="Opcional"
                        />
                    </label>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-md bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                    >
                        Registrar cobro
                    </button>
                </form>
            )}
            <FormErrors errors={form.errors} />

            {state.payments.length > 0 && (
                <div>
                    <div className="mb-1 text-xs font-medium text-slate-500">Cobros registrados</div>
                    <ul className="divide-y divide-slate-100 rounded-md border border-slate-200 bg-white text-xs">
                        {state.payments.map((payment) => (
                            <li key={payment.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                                <span className="text-slate-700">
                                    <strong className="text-slate-900">{money(payment.amount)}</strong> · {formatDate(payment.paid_at)} ·{' '}
                                    {payment.method}
                                    {payment.reference && <> · op. {payment.reference}</>}
                                </span>
                                {isAdmin && (
                                    <button type="button" onClick={() => remove(payment)} className="font-medium text-red-700 hover:underline">
                                        Anular
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

/** A ready-to-send reminder for the customer: amount, due date and the link to the document. */
export function reminderWhatsappHref(params: {
    phone?: string | null;
    customerName?: string | null;
    document: string;
    state: ReceivableState;
    publicToken: string;
}): string {
    const origin = typeof window !== 'undefined' ? window.location.origin : '';
    const { state } = params;
    const amount = formatMoney(state.overdue > 0 ? state.overdue : state.next_due_amount, state.currency);
    const when =
        state.overdue > 0
            ? `tiene un saldo vencido de ${amount}`
            : state.next_due_date
              ? `tiene una cuota de ${amount} que vence el ${formatDate(state.next_due_date)}`
              : `tiene un saldo de ${formatMoney(state.outstanding, state.currency)}`;
    const text = `Hola${params.customerName ? ` ${params.customerName}` : ''}, le recordamos que la factura ${params.document} ${when}. Puede ver el comprobante aquí: ${origin}/p/${params.publicToken}. ¡Gracias!`;

    const digits = (params.phone ?? '').replace(/\D/g, '');
    const local = digits.startsWith('51') && digits.length > 9 ? digits.slice(2) : digits;

    return `https://wa.me/${local ? `51${local}` : ''}?text=${encodeURIComponent(text)}`;
}
