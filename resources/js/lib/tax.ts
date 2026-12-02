import { InvoiceItem } from '@/types';

const round2 = (value: number): number => Math.round((value + Number.EPSILON) * 100) / 100;

export interface LiveTaxSummary {
    subtotal: number;
    igv: number;
    total: number;
    appliesDetraction: boolean;
    detractionCode: string;
    detractionAmount: number;
}

export function calculateLiveTaxes(docType: '01' | '03' | '07', lines: InvoiceItem[]): LiveTaxSummary {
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

    const appliesDetraction = docType === '01' && hasDetractionEligible && total > 700;

    return {
        subtotal,
        igv,
        total,
        appliesDetraction,
        detractionCode,
        detractionAmount: appliesDetraction ? round2(total * 0.12) : 0,
    };
}

export function formatPen(amount: number): string {
    return `S/ ${Number(amount || 0).toFixed(2)}`;
}
