import { FormErrors } from '@/components/FormErrors';
import { Customer } from '@/types';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

interface LookupResponse {
    found: boolean;
    manual_fallback: boolean;
    data: {
        docType: string;
        docNumber: string;
        name: string;
        address?: string | null;
    } | null;
}

interface CustomerLookupFieldProps {
    customers: Customer[];
    selectedCustomerId: number | '';
    onSelectCustomer: (customerId: number) => void;
    preferredDocType?: '1' | '6';
    error?: string;
}

export function CustomerLookupField({
    customers,
    selectedCustomerId,
    onSelectCustomer,
    preferredDocType = '6',
    error,
}: CustomerLookupFieldProps) {
    const [showNewForm, setShowNewForm] = useState(false);
    const [docType, setDocType] = useState<string>(preferredDocType);
    const [docNumber, setDocNumber] = useState('');
    const [name, setName] = useState('');
    const [address, setAddress] = useState('');
    const [phone, setPhone] = useState('');
    const [email, setEmail] = useState('');
    const [lookupLoading, setLookupLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [manualFallback, setManualFallback] = useState(false);
    const [lookupNotice, setLookupNotice] = useState<string | null>(null);
    const [formErrors, setFormErrors] = useState<Record<string, string>>({});
    const [pendingSelectDoc, setPendingSelectDoc] = useState<{ docType: string; docNumber: string } | null>(null);

    useEffect(() => {
        if (!pendingSelectDoc) {
            return;
        }
        const match = customers.find(
            (c) => c.doc_type === pendingSelectDoc.docType && c.doc_number === pendingSelectDoc.docNumber,
        );
        if (match) {
            onSelectCustomer(match.id);
            setPendingSelectDoc(null);
            setShowNewForm(false);
        }
    }, [customers, pendingSelectDoc, onSelectCustomer]);

    const handleLookup = async () => {
        setLookupNotice(null);
        setManualFallback(false);
        setFormErrors({});

        const existing = customers.find((c) => c.doc_type === docType && c.doc_number === docNumber.trim());
        if (existing) {
            onSelectCustomer(existing.id);
            setShowNewForm(false);
            return;
        }

        if (docType !== '1' && docType !== '6') {
            setManualFallback(true);
            setLookupNotice('Ingresa los datos manualmente para este tipo de documento.');
            return;
        }

        setLookupLoading(true);
        try {
            const params = new URLSearchParams({
                doc_type: docType,
                doc_number: docNumber.trim(),
            });
            const res = await fetch(`/customers/lookup?${params.toString()}`, {
                headers: { Accept: 'application/json' },
            });

            if (!res.ok) {
                setManualFallback(true);
                setLookupNotice('Verifica el formato del documento (RUC 11 dígitos, DNI 8 dígitos) o ingresa manualmente.');
                return;
            }

            const payload = (await res.json()) as LookupResponse;
            if (payload.found && payload.data) {
                setName(payload.data.name || '');
                setAddress(payload.data.address || '');
                setManualFallback(false);
                setLookupNotice('Datos encontrados. Verifica y guarda para seleccionar.');
            } else {
                setManualFallback(Boolean(payload.manual_fallback));
                setLookupNotice('No encontrado en consulta externa. Completa los campos manualmente.');
            }
        } catch {
            setManualFallback(true);
            setLookupNotice('Sin conexión con servicio de consulta. Ingresa los datos manualmente.');
        } finally {
            setLookupLoading(false);
        }
    };

    const handleSaveCustomer = () => {
        const nextErrors: Record<string, string> = {};
        if (!docNumber.trim()) {
            nextErrors.doc_number = 'El número de documento es obligatorio.';
        }
        if (!name.trim()) {
            nextErrors.name = 'La Razón Social / Nombre es obligatoria.';
        }
        if (Object.keys(nextErrors).length > 0) {
            setFormErrors(nextErrors);
            return;
        }

        setFormErrors({});
        setSaving(true);
        setPendingSelectDoc({ docType, docNumber: docNumber.trim() });

        router.post(
            '/customers',
            {
                doc_type: docType,
                doc_number: docNumber.trim(),
                name: name.trim(),
                address: address.trim() || null,
                phone: phone.trim() || null,
                email: email.trim() || null,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setFormErrors({});
                },
                onError: (validationErrors) => {
                    setPendingSelectDoc(null);
                    setFormErrors(validationErrors);
                },
                onFinish: () => setSaving(false),
            },
        );
    };

    return (
        <div className="space-y-3">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                <div className="flex-1">
                    <label className="mb-1 block text-sm font-medium text-slate-700">Cliente</label>
                    <select
                        value={selectedCustomerId}
                        onChange={(e) => onSelectCustomer(Number(e.target.value))}
                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-slate-900 focus:outline-none"
                    >
                        <option value="">Selecciona un cliente...</option>
                        {customers.map((customer) => (
                            <option key={customer.id} value={customer.id}>
                                [{customer.doc_type === '6' ? 'RUC' : customer.doc_type === '1' ? 'DNI' : 'DOC'}:{' '}
                                {customer.doc_number}] {customer.name}
                            </option>
                        ))}
                    </select>
                </div>
                <button
                    type="button"
                    onClick={() => setShowNewForm((prev) => !prev)}
                    className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                >
                    {showNewForm ? 'Cerrar búsqueda RUC/DNI' : '+ Buscar RUC / DNI'}
                </button>
            </div>

            {error && <p className="text-xs font-medium text-red-600">{error}</p>}

            {showNewForm && (
                <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <div className="grid gap-2 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-600">Tipo Doc.</label>
                            <select
                                value={docType}
                                onChange={(e) => setDocType(e.target.value)}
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
                                value={docNumber}
                                onChange={(e) => setDocNumber(e.target.value)}
                                placeholder={docType === '6' ? '20...' : '12345678'}
                                className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                            />
                        </div>
                        <div className="flex items-end">
                            <button
                                type="button"
                                onClick={handleLookup}
                                disabled={lookupLoading || !docNumber.trim()}
                                className="w-full rounded-md bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                {lookupLoading ? 'Consultando...' : 'Consultar SUNAT/RENIEC'}
                            </button>
                        </div>
                    </div>

                    {lookupNotice && (
                        <div
                            className={`rounded-md px-3 py-2 text-xs ${
                                manualFallback ? 'bg-amber-50 text-amber-800' : 'bg-blue-50 text-blue-800'
                            }`}
                        >
                            {lookupNotice}
                        </div>
                    )}

                    <FormErrors errors={formErrors} />

                    {(manualFallback || name !== '') && (
                        <div className="grid gap-2 sm:grid-cols-2">
                            <div className="sm:col-span-2">
                                <label className="mb-1 block text-xs font-medium text-slate-600">
                                    Razón Social / Nombre completo
                                </label>
                                <input
                                    type="text"
                                    value={name}
                                    onChange={(e) => setName(e.target.value)}
                                    className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <label className="mb-1 block text-xs font-medium text-slate-600">Dirección</label>
                                <input
                                    type="text"
                                    value={address}
                                    onChange={(e) => setAddress(e.target.value)}
                                    className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600">
                                    WhatsApp / Teléfono
                                </label>
                                <input
                                    type="text"
                                    value={phone}
                                    onChange={(e) => setPhone(e.target.value)}
                                    placeholder="999888777"
                                    className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-600">Email</label>
                                <input
                                    type="email"
                                    value={email}
                                    onChange={(e) => setEmail(e.target.value)}
                                    placeholder="cliente@empresa.pe"
                                    className="w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm"
                                />
                            </div>
                            <div className="sm:col-span-2 flex justify-end">
                                <button
                                    type="button"
                                    onClick={handleSaveCustomer}
                                    disabled={saving}
                                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50"
                                >
                                    {saving ? 'Guardando...' : 'Guardar y seleccionar cliente'}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
