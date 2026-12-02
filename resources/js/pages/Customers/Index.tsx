import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { Customer } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

export default function CustomersIndex({ customers }: { customers: Customer[] }) {
    const [lookupMessage, setLookupMessage] = useState<string | null>(null);
    const { data, setData, post, processing, errors, reset } = useForm({
        doc_type: '6',
        doc_number: '',
        name: '',
        address: '',
        phone: '',
        email: '',
    });

    const handleLookup = async () => {
        setLookupMessage(null);
        if (data.doc_type !== '1' && data.doc_type !== '6') {
            return;
        }
        try {
            const res = await fetch(
                `/customers/lookup?doc_type=${encodeURIComponent(data.doc_type)}&doc_number=${encodeURIComponent(data.doc_number)}`,
                { headers: { Accept: 'application/json' } },
            );
            if (!res.ok) {
                setLookupMessage('Formato inválido para consulta automática.');
                return;
            }
            const json = await res.json();
            if (json.found && json.data) {
                setData((prev) => ({
                    ...prev,
                    name: json.data.name || prev.name,
                    address: json.data.address || prev.address,
                }));
                setLookupMessage('Datos completados desde padrón.');
            } else {
                setLookupMessage('No encontrado en consulta externa; ingrésalo manualmente.');
            }
        } catch {
            setLookupMessage('Error de conexión con consulta; ingrésalo manualmente.');
        }
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        post('/customers', {
            onSuccess: () => reset('doc_number', 'name', 'address', 'phone', 'email'),
        });
    };

    return (
        <AppLayout>
            <Head title="Clientes" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Clientes</h1>
                    <p className="text-sm text-slate-600">Directorio RUC / DNI con caché de consulta</p>
                </div>

                <form onSubmit={handleSubmit} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Agregar o actualizar cliente</h2>
                    <FormErrors errors={errors} />
                    <div className="grid gap-3 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Tipo Doc.</label>
                            <select
                                value={data.doc_type}
                                onChange={(e) => setData('doc_type', e.target.value)}
                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                            >
                                <option value="6">RUC (6)</option>
                                <option value="1">DNI (1)</option>
                                <option value="0">Varios (0)</option>
                                <option value="4">CE (4)</option>
                                <option value="7">Pasaporte (7)</option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Número</label>
                            <input
                                type="text"
                                value={data.doc_number}
                                onChange={(e) => setData('doc_number', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                                required
                            />
                        </div>
                        <div className="flex items-end">
                            <button
                                type="button"
                                onClick={handleLookup}
                                className="w-full rounded-md border border-slate-300 bg-slate-50 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-100"
                            >
                                Consultar RUC / DNI
                            </button>
                        </div>
                    </div>

                    {lookupMessage && <p className="text-xs text-blue-700">{lookupMessage}</p>}

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Razón Social / Nombre</label>
                            <input
                                type="text"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                                required
                            />
                            {errors.name && <p className="text-xs text-red-600">{errors.name}</p>}
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Dirección</label>
                            <input
                                type="text"
                                value={data.address}
                                onChange={(e) => setData('address', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">WhatsApp / Teléfono</label>
                            <input
                                type="text"
                                value={data.phone}
                                onChange={(e) => setData('phone', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Email</label>
                            <input
                                type="email"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm"
                            />
                        </div>
                    </div>

                    <div className="flex justify-end">
                        <button
                            type="submit"
                            disabled={processing}
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            Guardar Cliente
                        </button>
                    </div>
                </form>

                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="divide-y divide-slate-100">
                        {customers.length === 0 ? (
                            <div className="p-6 text-center text-sm text-slate-500">Sin clientes registrados.</div>
                        ) : (
                            customers.map((customer) => (
                                <div key={customer.id} className="flex flex-col justify-between gap-1 p-4 sm:flex-row sm:items-center">
                                    <div>
                                        <div className="font-semibold text-slate-900">{customer.name}</div>
                                        <div className="text-xs text-slate-500">
                                            Doc ({customer.doc_type}): {customer.doc_number} · {customer.address ?? 'Sin dirección'}
                                        </div>
                                    </div>
                                    <div className="text-xs text-slate-600">
                                        {customer.phone && <span className="mr-3">Tel: {customer.phone}</span>}
                                        {customer.email && <span>{customer.email}</span>}
                                    </div>
                                </div>
                            ))
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
