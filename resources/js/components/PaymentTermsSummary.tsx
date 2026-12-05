import { formatMoney } from '@/lib/tax';
import { Installment } from '@/types';

type Props = {
    currency: string;
    exchangeRate?: number | null;
    paymentMethod?: 'contado' | 'credito';
    installments?: Installment[] | null;
};

const formatDate = (iso: string) => iso.split('-').reverse().join('/');

/** Currency, exchange rate and payment terms of a document, as printed on its PDF. */
export function PaymentTermsSummary({ currency, exchangeRate, paymentMethod, installments }: Props) {
    const isCredit = paymentMethod === 'credito' && (installments?.length ?? 0) > 0;
    const isForeign = currency !== 'PEN';

    if (!isCredit && !isForeign) {
        return null;
    }

    return (
        <div className="mb-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
            <div className="flex flex-wrap gap-x-4 gap-y-1">
                <span>
                    <strong>Moneda:</strong> {currency === 'USD' ? 'Dólares (US$)' : currency}
                </span>
                {isForeign && exchangeRate ? (
                    <span>
                        <strong>Tipo de cambio:</strong> {Number(exchangeRate).toFixed(3)}
                    </span>
                ) : null}
                <span>
                    <strong>Forma de pago:</strong> {isCredit ? 'Crédito' : 'Contado'}
                </span>
            </div>
            {isCredit && (
                <table className="mt-2 w-full max-w-sm">
                    <thead>
                        <tr className="text-left text-[11px] text-slate-500">
                            <th className="font-medium">Cuota</th>
                            <th className="font-medium">Vence</th>
                            <th className="text-right font-medium">Monto</th>
                        </tr>
                    </thead>
                    <tbody>
                        {installments!.map((row, index) => (
                            <tr key={index}>
                                <td>{row.number ?? index + 1}</td>
                                <td>{formatDate(row.due_date)}</td>
                                <td className="text-right">{formatMoney(row.amount, currency)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
        </div>
    );
}
