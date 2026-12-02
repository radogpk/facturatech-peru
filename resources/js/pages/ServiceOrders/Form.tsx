import { CustomerLookupField } from '@/components/CustomerLookupField';
import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { Customer } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent } from 'react';

export default function ServiceOrderForm({ customers }: { customers: Customer[] }) {
    const { data, setData, post, processing, errors } = useForm<{
        customer_id: number | '';
        device_type: string;
        brand_model: string;
        serial_number: string;
        problem_description: string;
        estimated_total: string;
    }>({
        customer_id: '',
        device_type: 'Laptop',
        brand_model: '',
        serial_number: '',
        problem_description: '',
        estimated_total: '0',
    });

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        post('/service-orders');
    };

    return (
        <AppLayout>
            <Head title="Nueva Orden Tech" />
            <form onSubmit={handleSubmit} className="mx-auto max-w-2xl space-y-5">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Recepción de Equipo Técnico</h1>
                    <p className="text-sm text-slate-600">Registra una nueva orden con código correlativo OS-</p>
                </div>

                <FormErrors errors={errors} />

                <div className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <CustomerLookupField
                        customers={customers}
                        selectedCustomerId={data.customer_id}
                        onSelectCustomer={(id) => setData('customer_id', id)}
                        preferredDocType="1"
                        error={errors.customer_id}
                    />

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Tipo de equipo</label>
                            <input
                                type="text"
                                value={data.device_type}
                                onChange={(e) => setData('device_type', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Marca y modelo</label>
                            <input
                                type="text"
                                value={data.brand_model}
                                onChange={(e) => setData('brand_model', e.target.value)}
                                placeholder="Lenovo ThinkPad T14"
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Número de serie</label>
                            <input
                                type="text"
                                value={data.serial_number}
                                onChange={(e) => setData('serial_number', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-sm font-medium text-slate-700">Total estimado (S/)</label>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={data.estimated_total}
                                onChange={(e) => setData('estimated_total', e.target.value)}
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                    </div>

                    <div>
                        <label className="mb-1 block text-sm font-medium text-slate-700">Problema reportado</label>
                        <textarea
                            rows={3}
                            value={data.problem_description}
                            onChange={(e) => setData('problem_description', e.target.value)}
                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            required
                        />
                    </div>
                </div>

                <div className="flex justify-end">
                    <button
                        type="submit"
                        disabled={processing || !data.customer_id}
                        className="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                    >
                        {processing ? 'Registrando...' : 'Registrar Orden'}
                    </button>
                </div>
            </form>
        </AppLayout>
    );
}
