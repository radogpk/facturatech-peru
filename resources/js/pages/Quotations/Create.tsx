import { CustomerLookupField } from '@/components/CustomerLookupField';
import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { calculateLiveTaxes, formatMoney, formatPen } from '@/lib/tax';
import { Customer, InvoiceItem, Item } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent, useMemo, useState } from 'react';

interface PrefillOrder {
    id: number;
    code: string;
    customer_id: number;
    description: string;
    estimated_total: number;
}

interface QuotationsCreateProps {
    customers: Customer[];
    items: Item[];
    serviceOrderId?: number | null;
    prefillOrder?: PrefillOrder | null;
}

type QuotationFormData = {
    customer_id: number | '';
    service_order_id: number | null;
    valid_until: string;
    currency: 'PEN' | 'USD';
    notes: string;
    items: InvoiceItem[];
};

const emptyLine = (): InvoiceItem => ({
    item_id: null,
    unit_code: 'NIU',
    description: '',
    quantity: 1,
    unit_price: 0,
    igv_type: '10',
    is_detraction_eligible: false,
    detraction_code: null,
});

export default function QuotationsCreate({ customers, items, serviceOrderId = null, prefillOrder = null }: QuotationsCreateProps) {
    const [selectedCatalogItemId, setSelectedCatalogItemId] = useState('');
    const defaultValidUntil = new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10);

    const initialItems: InvoiceItem[] = prefillOrder
        ? [
              {
                  item_id: null,
                  unit_code: 'ZZ',
                  description: prefillOrder.description,
                  quantity: 1,
                  unit_price: Number(prefillOrder.estimated_total) > 0 ? Number(prefillOrder.estimated_total) : 0,
                  igv_type: '10',
                  is_detraction_eligible: true,
                  detraction_code: '020',
              },
          ]
        : [emptyLine()];

    const { data, setData, post, processing, errors } = useForm<QuotationFormData>({
        customer_id: prefillOrder ? prefillOrder.customer_id : '',
        service_order_id: prefillOrder ? prefillOrder.id : serviceOrderId,
        valid_until: defaultValidUntil,
        currency: 'PEN',
        notes: '',
        items: initialItems,
    });

    const summary = useMemo(() => calculateLiveTaxes('01', data.items), [data.items]);

    const addFromCatalog = () => {
        const catalogItem = items.find((item) => item.id === Number(selectedCatalogItemId));
        if (!catalogItem) {
            return;
        }
        const nextLine: InvoiceItem = {
            item_id: catalogItem.id,
            unit_code: catalogItem.unit_code,
            description: catalogItem.name,
            quantity: 1,
            unit_price: Number(catalogItem.price_pen),
            igv_type: catalogItem.igv_type,
            is_detraction_eligible: Boolean(catalogItem.is_detraction_eligible),
            detraction_code: catalogItem.detraction_code ?? null,
        };
        const replaceFirstEmpty = data.items.length === 1 && !data.items[0].description && Number(data.items[0].unit_price) === 0;
        setData('items', replaceFirstEmpty ? [nextLine] : [...data.items, nextLine]);
        setSelectedCatalogItemId('');
    };

    const updateLine = (index: number, patch: Partial<InvoiceItem>) => {
        setData(
            'items',
            data.items.map((line, idx) => (idx === index ? { ...line, ...patch } : line)),
        );
    };

    const removeLine = (index: number) => {
        if (data.items.length <= 1) {
            return;
        }
        setData(
            'items',
            data.items.filter((_, idx) => idx !== index),
        );
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        post('/quotations');
    };

    return (
        <AppLayout>
            <Head title="Nueva Cotización" />
            <form onSubmit={handleSubmit} className="mx-auto max-w-3xl space-y-5">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Nueva Cotización</h1>
                    <p className="text-sm text-slate-600">Prepara una propuesta con PDF listo para compartir</p>
                </div>

                {prefillOrder && (
                    <div className="rounded-lg border border-blue-200 bg-blue-50 px-3 py-2 text-xs text-blue-800">
                        Pre-cargada desde la orden de servicio <strong>{prefillOrder.code}</strong>
                    </div>
                )}

                <FormErrors errors={errors} />

                <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <CustomerLookupField
                        customers={customers}
                        selectedCustomerId={data.customer_id}
                        onSelectCustomer={(id) => setData('customer_id', id)}
                        error={errors.customer_id}
                    />

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Válida hasta</label>
                            <input
                                type="date"
                                value={data.valid_until}
                                onChange={(e) => setData('valid_until', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label htmlFor="quotation_currency" className="mb-1 block text-sm font-medium text-slate-700">
                                Moneda
                            </label>
                            <select
                                id="quotation_currency"
                                value={data.currency}
                                onChange={(e) => setData('currency', e.target.value as 'PEN' | 'USD')}
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                            >
                                <option value="PEN">Soles (S/)</option>
                                <option value="USD">Dólares (US$)</option>
                            </select>
                            {data.currency === 'USD' && (
                                <p className="mt-1 text-xs text-amber-700">
                                    Los precios del catálogo están en soles: escribe los precios en dólares.
                                </p>
                            )}
                        </div>
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Notas / Garantía</label>
                            <input
                                type="text"
                                value={data.notes}
                                onChange={(e) => setData('notes', e.target.value)}
                                placeholder="Ej. Garantía 6 meses"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                            />
                        </div>
                    </div>
                </div>

                <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Ítems cotizados</h2>

                    <div className="flex flex-col gap-2 sm:flex-row">
                        <select
                            value={selectedCatalogItemId}
                            onChange={(e) => setSelectedCatalogItemId(e.target.value)}
                            className="flex-1 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                        >
                            <option value="">Agregar desde catálogo...</option>
                            {items.map((item) => (
                                <option key={item.id} value={item.id}>
                                    [{item.code}] {item.name} — {formatPen(item.price_pen)}
                                </option>
                            ))}
                        </select>
                        <button
                            type="button"
                            onClick={addFromCatalog}
                            disabled={!selectedCatalogItemId}
                            className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                        >
                            + Agregar
                        </button>
                    </div>

                    <div className="space-y-3">
                        {data.items.map((line, index) => (
                            <div key={index} className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
                                <div className="grid gap-2 sm:grid-cols-12">
                                    <div className="sm:col-span-6">
                                        <input
                                            type="text"
                                            value={line.description}
                                            onChange={(e) => updateLine(index, { description: e.target.value })}
                                            placeholder="Descripción"
                                            className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                            required
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <select
                                            value={line.unit_code}
                                            onChange={(e) => updateLine(index, { unit_code: e.target.value as 'NIU' | 'ZZ' })}
                                            className="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm"
                                        >
                                            <option value="NIU">NIU</option>
                                            <option value="ZZ">ZZ</option>
                                        </select>
                                    </div>
                                    <div className="sm:col-span-2">
                                        <input
                                            type="number"
                                            step="0.001"
                                            min="0.001"
                                            value={line.quantity}
                                            onChange={(e) => updateLine(index, { quantity: Number(e.target.value) })}
                                            className="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm"
                                            required
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0.01"
                                            value={line.unit_price}
                                            onChange={(e) => updateLine(index, { unit_price: Number(e.target.value) })}
                                            className="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm"
                                            required
                                        />
                                    </div>
                                </div>
                                <div className="flex items-center justify-between text-xs">
                                    <select
                                        value={line.igv_type}
                                        onChange={(e) => updateLine(index, { igv_type: e.target.value as '10' | '20' | '30' })}
                                        className="rounded-md border border-slate-300 bg-white px-2 py-1"
                                    >
                                        <option value="10">Gravado 18%</option>
                                        <option value="20">Exonerado</option>
                                        <option value="30">Inafecto</option>
                                    </select>
                                    {data.items.length > 1 && (
                                        <button type="button" onClick={() => removeLine(index)} className="font-medium text-red-600 hover:underline">
                                            Quitar
                                        </button>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>

                    <div className="flex items-center justify-between border-t border-slate-200 pt-3">
                        <button
                            type="button"
                            onClick={() => setData('items', [...data.items, emptyLine()])}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700"
                        >
                            + Línea manual
                        </button>
                        <div className="text-right text-sm">
                            <span className="text-slate-600">Total estimado: </span>
                            <span className="font-bold text-slate-900">{formatMoney(summary.total, data.currency)}</span>
                        </div>
                    </div>
                </div>

                <div className="flex justify-end">
                    <button
                        type="submit"
                        disabled={processing || !data.customer_id}
                        className="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                    >
                        {processing ? 'Guardando...' : 'Guardar Cotización'}
                    </button>
                </div>
            </form>
        </AppLayout>
    );
}
