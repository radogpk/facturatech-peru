import { FormErrors } from '@/components/FormErrors';
import { Customer } from '@/types';
import { useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type Props = {
    /** Given: edits that customer. Absent: adds a new one (or updates the one with the same RUC/DNI). */
    customer?: Customer;
    /** The RUC/DNI cannot change once documents were issued to it. */
    identityLocked?: boolean;
    onDone?: () => void;
};

const input = 'w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-sm disabled:bg-slate-100 disabled:text-slate-500';

export function CustomerForm({ customer, identityLocked = false, onDone }: Props) {
    const [lookupMessage, setLookupMessage] = useState<string | null>(null);
    const { data, setData, post, patch, processing, errors, reset } = useForm({
        doc_type: customer?.doc_type ?? '6',
        doc_number: customer?.doc_number ?? '',
        name: customer?.name ?? '',
        address: customer?.address ?? '',
        phone: customer?.phone ?? '',
        email: customer?.email ?? '',
    });

    const handleLookup = async () => {
        setLookupMessage(null);
        if (data.doc_type !== '1' && data.doc_type !== '6') {
            setLookupMessage('La consulta automática es solo para RUC y DNI.');
            return;
        }
        try {
            const res = await fetch(
                `/customers/lookup?doc_type=${encodeURIComponent(data.doc_type)}&doc_number=${encodeURIComponent(data.doc_number)}`,
                { headers: { Accept: 'application/json' } },
            );
            if (!res.ok) {
                setLookupMessage(data.doc_type === '6' ? 'El RUC debe tener 11 dígitos.' : 'El DNI debe tener 8 dígitos.');
                return;
            }
            const json = await res.json();
            if (json.found && json.data) {
                setData((prev) => ({ ...prev, name: json.data.name || prev.name, address: json.data.address || prev.address }));
                setLookupMessage('Datos completados desde el padrón.');
            } else {
                setLookupMessage('No se encontró en la consulta; ingrésalo manualmente.');
            }
        } catch {
            setLookupMessage('Sin conexión con la consulta; ingrésalo manualmente.');
        }
    };

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setLookupMessage(null);
                if (!customer) {
                    reset('doc_number', 'name', 'address', 'phone', 'email');
                }
                onDone?.();
            },
        };
        if (customer) {
            patch(`/customers/${customer.id}`, options);
        } else {
            post('/customers', options);
        }
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-3">
            <FormErrors errors={errors} />
            <div className="grid gap-3 sm:grid-cols-3">
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">Tipo de documento</label>
                    <select
                        value={data.doc_type}
                        onChange={(e) => setData('doc_type', e.target.value)}
                        disabled={identityLocked}
                        className={`${input} bg-white`}
                    >
                        <option value="6">RUC</option>
                        <option value="1">DNI</option>
                        <option value="0">Sin documento</option>
                        <option value="4">Carné de extranjería</option>
                        <option value="7">Pasaporte</option>
                    </select>
                </div>
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">Número</label>
                    <input
                        type="text"
                        inputMode="numeric"
                        value={data.doc_number}
                        onChange={(e) => setData('doc_number', e.target.value.trim())}
                        disabled={identityLocked}
                        className={input}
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
            {identityLocked && (
                <p className="text-xs text-slate-500">
                    El RUC/DNI no se puede cambiar porque ya tiene comprobantes emitidos. Si cambió de documento, regístralo como otro cliente.
                </p>
            )}
            {lookupMessage && <p className="text-xs text-blue-700">{lookupMessage}</p>}

            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">Razón social / Nombre</label>
                    <input type="text" value={data.name} onChange={(e) => setData('name', e.target.value)} className={input} required />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">Dirección</label>
                    <input type="text" value={data.address} onChange={(e) => setData('address', e.target.value)} className={input} />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">WhatsApp / Teléfono</label>
                    <input type="tel" value={data.phone} onChange={(e) => setData('phone', e.target.value)} className={input} />
                </div>
                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">Correo</label>
                    <input type="email" value={data.email} onChange={(e) => setData('email', e.target.value)} className={input} />
                </div>
            </div>

            <div className="flex justify-end gap-2">
                {onDone && customer && (
                    <button
                        type="button"
                        onClick={onDone}
                        className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                    >
                        Cancelar
                    </button>
                )}
                <button
                    type="submit"
                    disabled={processing}
                    className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60"
                >
                    {customer ? 'Guardar cambios' : 'Guardar cliente'}
                </button>
            </div>
        </form>
    );
}
