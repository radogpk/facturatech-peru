import { InvoiceItem } from '@/types';

const round2 = (value: number): number => Math.round((value + Number.EPSILON) * 100) / 100;

export interface LiveTaxSummary {
    subtotal: number;
    igv: number;
    total: number;
    appliesDetraction: boolean;
    detractionCode: string;
    /** Always in soles, as SUNAT takes it. */
    detractionAmount: number;
    /** What the customer pays the seller: the total minus the detraction, in the document currency. */
    netPending: number;
    /** The total in soles, for the S/ 700 thresholds. */
    totalInSoles: number;
}

/** @param exchangeRate soles per unit of the document currency (1 for soles) */
export function calculateLiveTaxes(docType: '01' | '03' | '07', lines: InvoiceItem[], exchangeRate = 1): LiveTaxSummary {
    let subtotal = 0;
    let igv = 0;
    let total = 0;
    let hasDetractionEligible = false;
    let detractionCode = '020';

    for (const line of lines) {
        const qty = Number(line.quantity) || 0;
        const unitPrice = Number(line.unit_price) || 0;
        const lineTotal = round2(qty * unitPrice);
        const lineBase = line.igv_type === '10' ? round2(lineTotal / 1.18) : lineTotal;
        const lineIgv = round2(lineTotal - lineBase);

        subtotal = round2(subtotal + lineBase);
        igv = round2(igv + lineIgv);
        total = round2(total + lineTotal);

        if (line.is_detraction_eligible) {
            hasDetractionEligible = true;
            detractionCode = line.detraction_code || '020';
        }
    }

    const rate = exchangeRate > 0 ? exchangeRate : 1;
    const totalInSoles = round2(total * rate);
    const appliesDetraction = docType === '01' && hasDetractionEligible && totalInSoles > 700;

    return {
        subtotal,
        igv,
        total,
        appliesDetraction,
        detractionCode,
        detractionAmount: appliesDetraction ? round2(total * rate * 0.12) : 0,
        netPending: appliesDetraction ? round2(total - round2(total * 0.12)) : total,
        totalInSoles,
    };
}

export const CURRENCY_SYMBOLS: Record<string, string> = { PEN: 'S/', USD: 'US$' };

export function formatMoney(amount: number | string | null | undefined, currency = 'PEN'): string {
    return `${CURRENCY_SYMBOLS[currency] ?? currency} ${Number(amount || 0).toFixed(2)}`;
}

export function formatPen(amount: number | string | null | undefined): string {
    return formatMoney(amount, 'PEN');
}

/**
 * Splits what the customer owes into equal installments, due every `everyDays` days from today.
 * The last one absorbs the rounding so they always add up exactly.
 */
export function splitInstallments(amount: number, count: number, everyDays: number, from = new Date()): { amount: string; due_date: string }[] {
    const n = Math.max(1, Math.min(36, Math.floor(count) || 1));
    const days = Math.max(1, Math.floor(everyDays) || 30);
    const each = Math.floor((amount / n) * 100) / 100;

    return Array.from({ length: n }, (_, i) => {
        const due = new Date(from.getFullYear(), from.getMonth(), from.getDate() + days * (i + 1));
        const value = i === n - 1 ? round2(amount - each * (n - 1)) : each;
        const iso = `${due.getFullYear()}-${String(due.getMonth() + 1).padStart(2, '0')}-${String(due.getDate()).padStart(2, '0')}`;

        return { amount: value.toFixed(2), due_date: iso };
    });
}
