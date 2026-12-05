import { CustomerLookupField } from '@/components/CustomerLookupField';
import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { calculateLiveTaxes, formatMoney, formatPen, splitInstallments } from '@/lib/tax';
import { Customer, InvoiceItem, InvoicePrefill, Item } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent, KeyboardEvent, useEffect, useMemo, useState } from 'react';

interface InvoicesCreateProps {
    customers: Customer[];
    items: Item[];
    prefill?: InvoicePrefill | null;
    /** SUNAT rate of the day, loaded after the page shows; null when SUNAT could not be reached. */
    exchangeRate?: { date: string; buy: number; sell: number } | null;
}

type InstallmentRow = { amount: string; due_date: string };

type InvoiceFormData = {
    doc_type: '01' | '03';
    customer_id: number | '';
    quotation_id: number | null;
    service_order_id: number | null;
    items: InvoiceItem[];
    currency: 'PEN' | 'USD';
    exchange_rate: string;
    payment_method: 'contado' | 'credito';
    installments: InstallmentRow[];
};

const round2 = (value: number): number => Math.round((value + Number.EPSILON) * 100) / 100;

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

export default function InvoicesCreate({ customers, items, prefill, exchangeRate }: InvoicesCreateProps) {
    const [step, setStep] = useState<1 | 2 | 3>(1);
    const [selectedCatalogItemId, setSelectedCatalogItemId] = useState<string>('');
    const [installmentCount, setInstallmentCount] = useState(1);
    const [installmentDays, setInstallmentDays] = useState(30);

    const { data, setData, post, processing, errors, transform } = useForm<InvoiceFormData>({
        currency: prefill?.currency ?? 'PEN',
        exchange_rate: '',
        payment_method: 'contado',
        installments: [],
        doc_type: prefill?.doc_type ?? '01',
        customer_id: prefill?.customer_id ?? '',
        quotation_id: prefill?.quotation_id ?? null,
        service_order_id: prefill?.service_order_id ?? null,
        items:
            prefill?.items && prefill.items.length > 0
                ? prefill.items.map((row) => ({
                      item_id: row.item_id ?? null,
                      unit_code: row.unit_code,
                      description: row.description,
                      quantity: Number(row.quantity),
                      unit_price: Number(row.unit_price),
                      igv_type: row.igv_type,
                      is_detraction_eligible: Boolean(row.is_detraction_eligible),
                      detraction_code: row.detraction_code ?? null,
                  }))
                : [emptyLine()],
    });

    const isUsd = data.currency === 'USD';
    const rate = isUsd ? Number(data.exchange_rate) || 0 : 1;
    const summary = useMemo(() => calculateLiveTaxes(data.doc_type, data.items, rate || 1), [data.doc_type, data.items, rate]);
    const money = (amount: number | string | null | undefined) => formatMoney(amount, data.currency);
    const isCredit = data.doc_type === '01' && data.payment_method === 'credito';
    const installmentsSum = round2(data.installments.reduce((sum, row) => sum + (Number(row.amount) || 0), 0));
    const installmentsMatch = Math.abs(installmentsSum - summary.netPending) < 0.01;

    // The SUNAT rate arrives after the page renders: use it unless the user already typed one.
    useEffect(() => {
        if (exchangeRate?.sell && data.exchange_rate === '') {
            setData('exchange_rate', exchangeRate.sell.toFixed(3));
        }
    }, [exchangeRate, data.exchange_rate, setData]);

    const generateInstallments = () => setData('installments', splitInstallments(summary.netPending, installmentCount, installmentDays));

    const updateInstallment = (index: number, patch: Partial<InstallmentRow>) =>
        setData(
            'installments',
            data.installments.map((row, idx) => (idx === index ? { ...row, ...patch } : row)),
        );
    const selectedCustomer = useMemo(() => customers.find((c) => c.id === data.customer_id), [customers, data.customer_id]);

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
            unit_price: isUsd && rate > 0 ? round2(Number(catalogItem.price_pen) / rate) : Number(catalogItem.price_pen),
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
        if (step !== 3) {
            return;
        }
        transform((form) => ({
            ...form,
            exchange_rate: form.currency === 'USD' ? form.exchange_rate : null,
            payment_method: isCredit ? 'credito' : 'contado',
            installments: isCredit ? form.installments : [],
        }));
        post('/invoices');
    };

    const handleFormKeyDown = (e: KeyboardEvent<HTMLFormElement>) => {
        if (e.key === 'Enter') {
            const target = e.target as HTMLElement;
            if (target.tagName === 'INPUT' || target.tagName === 'SELECT') {
                e.preventDefault();
            }
        }
    };

    return (
        <AppLayout>
            <Head title="Emitir Comprobante" />
            <form onSubmit={handleSubmit} onKeyDown={handleFormKeyDown} className="mx-auto max-w-3xl space-y-5">
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Emisión Rápida SUNAT</h1>
                        <p className="text-sm text-slate-600">
                            {prefill?.quotation_id
                                ? `Convirtiendo cotización #${prefill.quotation_id}`
                                : 'Wizard de 3 pasos para Factura o Boleta Electrónica'}
                        </p>
                    </div>
                    <div className="flex gap-1.5">
                        {([1, 2, 3] as const).map((s) => (
                            <button
                                key={s}
                                type="button"
                                onClick={() => setStep(s)}
                                className={`rounded-full px-3 py-1 text-xs font-semibold ${
                                    step === s ? 'bg-slate-900 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200'
                                }`}
                            >
                                Paso {s}
                            </button>
                        ))}
                    </div>
                </div>

                <FormErrors errors={errors} />

                {step === 1 && (
                    <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <h2 className="text-sm font-semibold text-slate-900">1. Tipo de comprobante y cliente</h2>

                        <div className="grid grid-cols-2 gap-3">
                            <button
                                type="button"
                                onClick={() => setData('doc_type', '01')}
                                className={`rounded-lg border p-3 text-left ${
                                    data.doc_type === '01' ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-800'
                                }`}
                            >
                                <div className="text-sm font-bold">Factura (01)</div>
                                <div className="text-xs opacity-80">Serie F001 · Requiere RUC</div>
                            </button>
                            <button
                                type="button"
                                onClick={() => setData('doc_type', '03')}
                                className={`rounded-lg border p-3 text-left ${
                                    data.doc_type === '03' ? 'border-slate-900 bg-slate-900 text-white' : 'border-slate-200 bg-white text-slate-800'
                                }`}
                            >
                                <div className="text-sm font-bold">Boleta (03)</div>
                                <div className="text-xs opacity-80">Serie B001 · DNI / Varios</div>
                            </button>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label htmlFor="currency" className="mb-1 block text-xs font-medium text-slate-700">
                                    Moneda
                                </label>
                                <select
                                    id="currency"
                                    value={data.currency}
                                    onChange={(e) => setData('currency', e.target.value as 'PEN' | 'USD')}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                >
                                    <option value="PEN">Soles (S/)</option>
                                    <option value="USD">Dólares (US$)</option>
                                </select>
                            </div>
                            {isUsd && (
                                <div>
                                    <label htmlFor="exchange_rate" className="mb-1 block text-xs font-medium text-slate-700">
                                        Tipo de cambio (S/ por US$)
                                    </label>
                                    <input
                                        id="exchange_rate"
                                        type="number"
                                        step="0.001"
                                        min="2"
                                        max="10"
                                        value={data.exchange_rate}
                                        onChange={(e) => setData('exchange_rate', e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    />
                                    <p className="mt-1 text-[11px] text-slate-500">
                                        {exchangeRate
                                            ? `Venta SUNAT del ${exchangeRate.date.split('-').reverse().join('/')}: ${exchangeRate.sell.toFixed(3)}`
                                            : exchangeRate === null
                                              ? 'No se pudo consultar SUNAT: escribe el tipo de cambio venta del día.'
                                              : 'Consultando el tipo de cambio de SUNAT…'}
                                    </p>
                                </div>
                            )}
                        </div>

                        <CustomerLookupField
                            customers={customers}
                            selectedCustomerId={data.customer_id}
                            onSelectCustomer={(id) => setData('customer_id', id)}
                            preferredDocType={data.doc_type === '01' ? '6' : '1'}
                            error={errors.customer_id}
                        />

                        {data.doc_type === '01' && selectedCustomer && selectedCustomer.doc_type !== '6' && (
                            <div className="rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800">
                                Atención: La Factura requiere que el cliente tenga RUC (tipo 6).
                            </div>
                        )}

                        {!data.customer_id && (
                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-2.5 text-xs text-slate-600">
                                Selecciona o registra un cliente para continuar al paso de ítems.
                            </div>
                        )}

                        <div className="flex justify-end">
                            <button
                                type="button"
                                onClick={() => setStep(2)}
                                disabled={!data.customer_id || (isUsd && rate <= 0)}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                Continuar a ítems →
                            </button>
                        </div>
                    </div>
                )}

                {step === 2 && (
                    <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <h2 className="text-sm font-semibold text-slate-900">2. Productos y servicios</h2>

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
                                        {item.is_detraction_eligible ? ' (Detracción)' : ''}
                                    </option>
                                ))}
                            </select>
                            <button
                                type="button"
                                onClick={addFromCatalog}
                                disabled={!selectedCatalogItemId}
                                className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50"
                            >
                                + Agregar ítem
                            </button>
                        </div>

                        <div className="space-y-3">
                            {data.items.map((line, index) => (
                                <div key={index} className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-3">
                                    <div className="grid gap-2 sm:grid-cols-12">
                                        <div className="sm:col-span-6">
                                            <label className="mb-1 block text-xs font-medium text-slate-600">Descripción</label>
                                            <input
                                                type="text"
                                                value={line.description}
                                                onChange={(e) => updateLine(index, { description: e.target.value })}
                                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                                required
                                            />
                                        </div>
                                        <div className="sm:col-span-2">
                                            <label className="mb-1 block text-xs font-medium text-slate-600">Unidad</label>
                                            <select
                                                value={line.unit_code}
                                                onChange={(e) => updateLine(index, { unit_code: e.target.value as 'NIU' | 'ZZ' })}
                                                className="w-full rounded-md border border-slate-300 bg-white px-2 py-1.5 text-sm"
                                            >
                                                <option value="NIU">NIU (Bien)</option>
                                                <option value="ZZ">ZZ (Serv.)</option>
                                            </select>
                                        </div>
                                        <div className="sm:col-span-2">
                                            <label className="mb-1 block text-xs font-medium text-slate-600">Cant.</label>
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
                                            <label className="mb-1 block text-xs font-medium text-slate-600">P. Unit (inc. IGV)</label>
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

                                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                                        <div className="flex flex-wrap items-center gap-3">
                                            <select
                                                value={line.igv_type}
                                                onChange={(e) =>
                                                    updateLine(index, {
                                                        igv_type: e.target.value as '10' | '20' | '30',
                                                    })
                                                }
                                                className="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs"
                                            >
                                                <option value="10">Gravado 18% (10)</option>
                                                <option value="20">Exonerado (20)</option>
                                                <option value="30">Inafecto (30)</option>
                                            </select>

                                            <label className="flex items-center gap-1.5 text-xs text-slate-700">
                                                <input
                                                    type="checkbox"
                                                    checked={Boolean(line.is_detraction_eligible)}
                                                    onChange={(e) =>
                                                        updateLine(index, {
                                                            is_detraction_eligible: e.target.checked,
                                                            detraction_code: e.target.checked ? line.detraction_code || '020' : null,
                                                        })
                                                    }
                                                />
                                                Afecto a detracción (Cód. 020)
                                            </label>
                                        </div>

                                        <div className="flex items-center gap-3">
                                            <span className="text-xs font-semibold text-slate-700">
                                                Subtotal línea: {money((Number(line.quantity) || 0) * (Number(line.unit_price) || 0))}
                                            </span>
                                            {data.items.length > 1 && (
                                                <button
                                                    type="button"
                                                    onClick={() => removeLine(index)}
                                                    className="text-xs font-medium text-red-600 hover:underline"
                                                >
                                                    Quitar
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>

                        <div className="flex items-center justify-between">
                            <button
                                type="button"
                                onClick={() => setData('items', [...data.items, emptyLine()])}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                            >
                                + Línea manual
                            </button>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => setStep(1)}
                                    className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700"
                                >
                                    ← Atrás
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setStep(3)}
                                    className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                                >
                                    Revisar y emitir →
                                </button>
                            </div>
                        </div>
                    </div>
                )}

                {step === 3 && (
                    <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <h2 className="text-sm font-semibold text-slate-900">3. Resumen e IGV antes de firmar</h2>

                        <div className="rounded-lg bg-slate-50 p-3 text-sm">
                            <div>
                                <span className="font-medium text-slate-600">Comprobante:</span>{' '}
                                <span className="font-semibold text-slate-900">
                                    {data.doc_type === '01' ? 'Factura Electrónica (F001)' : 'Boleta de Venta (B001)'}
                                </span>
                            </div>
                            <div className="mt-1">
                                <span className="font-medium text-slate-600">Cliente:</span>{' '}
                                <span className="font-semibold text-slate-900">
                                    {selectedCustomer ? `${selectedCustomer.name} (${selectedCustomer.doc_number})` : 'Sin cliente seleccionado'}
                                </span>
                            </div>
                        </div>

                        {data.doc_type === '03' && summary.totalInSoles > 700 && selectedCustomer?.doc_type === '0' && (
                            <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800">
                                <strong>SUNAT requiere identificar al comprador:</strong> las Boletas mayores a S/ 700.00 no pueden emitirse a
                                Clientes Varios (Doc. 0). Regresa al Paso 1 para elegir DNI, CE o Pasaporte.
                            </div>
                        )}

                        {data.doc_type === '01' && selectedCustomer && selectedCustomer.doc_type !== '6' && (
                            <div className="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800">
                                <strong>La Factura exige RUC (tipo 6):</strong> regresa al Paso 1 para seleccionar un cliente con RUC o cambiar a
                                Boleta.
                            </div>
                        )}

                        {summary.appliesDetraction && (
                            <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900">
                                <div className="font-bold">Detracción 12% Cód. {summary.detractionCode}</div>
                                <div className="mt-0.5 text-xs">
                                    Operación sujeta al SPOT (Cód. 1001). Monto estimado a detraer:{' '}
                                    <strong>{formatPen(summary.detractionAmount)}</strong>
                                </div>
                            </div>
                        )}

                        <div className="space-y-1.5 border-t border-slate-200 pt-3 text-sm">
                            <div className="flex justify-between text-slate-600">
                                <span>Op. Gravada / Base</span>
                                <span>{money(summary.subtotal)}</span>
                            </div>
                            <div className="flex justify-between text-slate-600">
                                <span>IGV (18%)</span>
                                <span>{money(summary.igv)}</span>
                            </div>
                            <div className="flex justify-between text-base font-bold text-slate-900">
                                <span>Total a pagar</span>
                                <span>{money(summary.total)}</span>
                            </div>
                            {isUsd && (
                                <div className="flex justify-between text-xs text-slate-500">
                                    <span>Equivalente al tipo de cambio {Number(data.exchange_rate).toFixed(3)}</span>
                                    <span>{formatPen(summary.totalInSoles)}</span>
                                </div>
                            )}
                        </div>

                        {data.doc_type === '01' && (
                            <fieldset className="space-y-3 border-t border-slate-200 pt-3">
                                <legend className="text-sm font-semibold text-slate-900">Forma de pago</legend>
                                <div className="grid grid-cols-2 gap-2">
                                    {(['contado', 'credito'] as const).map((method) => (
                                        <label
                                            key={method}
                                            className={`flex cursor-pointer items-center gap-2 rounded-lg border p-2.5 text-sm ${
                                                data.payment_method === method ? 'border-slate-900 bg-slate-50 font-semibold' : 'border-slate-200'
                                            }`}
                                        >
                                            <input
                                                type="radio"
                                                name="payment_method"
                                                value={method}
                                                checked={data.payment_method === method}
                                                onChange={() => {
                                                    setData((form) => ({
                                                        ...form,
                                                        payment_method: method,
                                                        installments:
                                                            method === 'credito' && form.installments.length === 0
                                                                ? splitInstallments(summary.netPending, installmentCount, installmentDays)
                                                                : form.installments,
                                                    }));
                                                }}
                                            />
                                            {method === 'contado' ? 'Contado' : 'Crédito (en cuotas)'}
                                        </label>
                                    ))}
                                </div>

                                {isCredit && (
                                    <div className="space-y-3 rounded-lg bg-slate-50 p-3">
                                        <div className="flex flex-wrap items-end gap-2">
                                            <div>
                                                <label htmlFor="installment_count" className="mb-1 block text-[11px] font-medium text-slate-600">
                                                    Cuotas
                                                </label>
                                                <input
                                                    id="installment_count"
                                                    type="number"
                                                    min={1}
                                                    max={36}
                                                    value={installmentCount}
                                                    onChange={(e) => setInstallmentCount(Number(e.target.value))}
                                                    className="w-20 rounded-md border border-slate-300 px-2 py-1.5 text-sm"
                                                />
                                            </div>
                                            <div>
                                                <label htmlFor="installment_days" className="mb-1 block text-[11px] font-medium text-slate-600">
                                                    Cada (días)
                                                </label>
                                                <input
                                                    id="installment_days"
                                                    type="number"
                                                    min={1}
                                                    value={installmentDays}
                                                    onChange={(e) => setInstallmentDays(Number(e.target.value))}
                                                    className="w-20 rounded-md border border-slate-300 px-2 py-1.5 text-sm"
                                                />
                                            </div>
                                            <button
                                                type="button"
                                                onClick={generateInstallments}
                                                className="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                            >
                                                Repartir en cuotas
                                            </button>
                                        </div>

                                        <table className="w-full text-sm">
                                            <thead>
                                                <tr className="text-left text-[11px] text-slate-500">
                                                    <th className="pb-1 font-medium">Cuota</th>
                                                    <th className="pb-1 font-medium">Vence</th>
                                                    <th className="pb-1 text-right font-medium">Monto ({data.currency === 'USD' ? 'US$' : 'S/'})</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {data.installments.map((row, index) => (
                                                    <tr key={index}>
                                                        <td className="py-1 text-slate-600">{index + 1}</td>
                                                        <td className="py-1">
                                                            <input
                                                                type="date"
                                                                aria-label={`Vencimiento de la cuota ${index + 1}`}
                                                                value={row.due_date}
                                                                onChange={(e) => updateInstallment(index, { due_date: e.target.value })}
                                                                className="rounded-md border border-slate-300 px-2 py-1 text-sm"
                                                            />
                                                        </td>
                                                        <td className="py-1 text-right">
                                                            <input
                                                                type="number"
                                                                step="0.01"
                                                                min="0.01"
                                                                aria-label={`Monto de la cuota ${index + 1}`}
                                                                value={row.amount}
                                                                onChange={(e) => updateInstallment(index, { amount: e.target.value })}
                                                                className="w-28 rounded-md border border-slate-300 px-2 py-1 text-right text-sm"
                                                            />
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>

                                        <p className={`text-xs ${installmentsMatch ? 'text-slate-600' : 'font-semibold text-red-700'}`}>
                                            Las cuotas suman {money(installmentsSum)}; deben sumar {money(summary.netPending)}
                                            {summary.appliesDetraction
                                                ? ' (total menos la detracción, que el cliente deposita en el Banco de la Nación).'
                                                : '.'}
                                        </p>
                                    </div>
                                )}
                            </fieldset>
                        )}

                        <div className="flex justify-between pt-2">
                            <button
                                type="button"
                                onClick={() => setStep(2)}
                                className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm text-slate-700"
                            >
                                ← Editar ítems
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    processing ||
                                    !data.customer_id ||
                                    (data.doc_type === '03' && summary.totalInSoles > 700 && selectedCustomer?.doc_type === '0') ||
                                    (isUsd && rate <= 0) ||
                                    (isCredit && (data.installments.length === 0 || !installmentsMatch)) ||
                                    (data.doc_type === '01' && Boolean(selectedCustomer) && selectedCustomer?.doc_type !== '6')
                                }
                                className="rounded-lg bg-emerald-600 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                            >
                                {processing ? 'Firmando XML...' : 'Emitir Comprobante SUNAT'}
                            </button>
                        </div>
                    </div>
                )}
            </form>
        </AppLayout>
    );
}
