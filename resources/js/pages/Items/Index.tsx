import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { Item } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

export default function ItemsIndex({ items }: { items: Item[] }) {
    const { data, setData, post, processing, errors, reset } = useForm<{
        type: string;
        code: string;
        name: string;
        unit_code: string;
        price_pen: string;
        igv_type: string;
        is_detraction_eligible: boolean;
        detraction_code: string;
    }>({
        type: 'product',
        code: '',
        name: '',
        unit_code: 'NIU',
        price_pen: '',
        igv_type: '10',
        is_detraction_eligible: false,
        detraction_code: '',
    });

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        post('/items', {
            onSuccess: () => reset('code', 'name', 'price_pen', 'detraction_code'),
        });
    };

    return (
        <AppLayout>
            <Head title="Catálogo" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Catálogo de Productos y Servicios</h1>
                    <p className="text-sm text-slate-600">Ítems con código SUNAT, IGV y marca de detracción</p>
                </div>

                <form onSubmit={handleSubmit} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Nuevo ítem</h2>
                    <FormErrors errors={errors} />
                    <div className="grid gap-3 sm:grid-cols-4">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Tipo</label>
                            <select
                                value={data.type}
                                onChange={(e) => {
                                    const nextType = e.target.value;
                                    setData((prev) => ({
                                        ...prev,
                                        type: nextType,
                                        unit_code: nextType === 'service' ? 'ZZ' : 'NIU',
                                    }));
                                }}
                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                            >
                                <option value="product">Producto</option>
                                <option value="service">Servicio</option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Código</label>
                            <input
                                type="text"
                                value={data.code}
                                onChange={(e) => setData('code', e.target.value)}
                                placeholder="PRD-001"
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                                required
                            />
                            {errors.code && <p className="text-xs text-red-600">{errors.code}</p>}
                        </div>
                        <div className="sm:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-600">Nombre</label>
                            <input
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Unidad</label>
                            <select
                                value={data.unit_code}
                                onChange={(e) => setData('unit_code', e.target.value)}
                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                            >
                                <option value="NIU">NIU (Unidad)</option>
                                <option value="ZZ">ZZ (Servicio)</option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Precio S/ (inc. IGV)</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0.01"
                                value={data.price_pen}
                                onChange={(e) => setData('price_pen', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Afectación IGV</label>
                            <select
                                value={data.igv_type}
                                onChange={(e) => setData('igv_type', e.target.value)}
                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                            >
                                <option value="10">Gravado 18% (10)</option>
                                <option value="20">Exonerado (20)</option>
                                <option value="30">Inafecto (30)</option>
                            </select>
                        </div>
                        <div className="flex items-center gap-2 pt-5">
                            <input
                                id="detraction_check"
                                type="checkbox"
                                checked={data.is_detraction_eligible}
                                onChange={(e) =>
                                    setData((prev) => ({
                                        ...prev,
                                        is_detraction_eligible: e.target.checked,
                                        detraction_code: e.target.checked ? prev.detraction_code || '020' : '',
                                    }))
                                }
                            />
                            <label htmlFor="detraction_check" className="text-xs font-medium text-slate-700">
                                Detracción 12% (Cód. 020)
                            </label>
                        </div>
                    </div>

                    <div className="flex justify-end">
                        <button
                            type="submit"
                            disabled={processing}
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Guardar Ítem
                        </button>
                    </div>
                </form>

                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="divide-y divide-slate-100">
                        {items.length === 0 ? (
                            <div className="p-6 text-center text-sm text-slate-500">Sin ítems en catálogo.</div>
                        ) : (
                            items.map((item) => (
                                <div key={item.id} className="flex flex-col justify-between gap-2 p-4 sm:flex-row sm:items-center">
                                    <div>
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono text-xs text-slate-500">{item.code}</span>
                                            <span className="font-semibold text-slate-900">{item.name}</span>
                                            {item.is_detraction_eligible && (
                                                <span className="rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700">
                                                    Detracción {item.detraction_code ?? '020'}
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            {item.type} · {item.unit_code} · IGV {item.igv_type}
                                        </div>
                                    </div>
                                    <div className="text-sm font-bold text-slate-900">{formatPen(item.price_pen)}</div>
                                </div>
                            ))
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
