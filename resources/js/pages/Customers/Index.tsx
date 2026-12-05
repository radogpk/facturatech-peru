import { CustomerForm } from '@/components/CustomerForm';
import { Pagination } from '@/components/Pagination';
import AppLayout from '@/layouts/AppLayout';
import { Customer, Paginated } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

type Row = Customer & { invoices_count: number; owes: boolean };

type Props = {
    customers: Paginated<Row>;
    filters: { q: string };
};

const docLabel: Record<string, string> = { '6': 'RUC', '1': 'DNI', '4': 'C.E.', '7': 'Pasaporte', '0': 'Sin doc.' };

export default function CustomersIndex({ customers, filters }: Props) {
    const [search, setSearch] = useState(filters.q);
    const [showForm, setShowForm] = useState(false);
    const firstRender = useRef(true);

    // Searches in the database a moment after the user stops typing, not on every key.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timer = setTimeout(() => {
            const q = search.trim();
            router.get('/customers', q ? { q } : {}, { preserveState: true, preserveScroll: true, replace: true, only: ['customers', 'filters'] });
        }, 350);
        return () => clearTimeout(timer);
    }, [search]);

    return (
        <AppLayout>
            <Head title="Clientes" />
            <div className="space-y-5">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Clientes</h1>
                        <p className="text-sm text-slate-600">Toca un cliente para ver lo que compró, lo que debe y sus equipos.</p>
                    </div>
                    <button
                        type="button"
                        onClick={() => setShowForm((value) => !value)}
                        className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        {showForm ? 'Cerrar' : '+ Nuevo cliente'}
                    </button>
                </div>

                {showForm && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <h2 className="mb-3 text-sm font-semibold text-slate-900">Nuevo cliente</h2>
                        <CustomerForm onDone={() => setShowForm(false)} />
                    </div>
                )}

                <input
                    type="search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Buscar por nombre, RUC, DNI, teléfono o correo..."
                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm shadow-xs sm:max-w-md"
                />

                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs">
                    {customers.data.length === 0 ? (
                        <div className="p-6 text-center text-sm text-slate-500">
                            {filters.q ? 'Sin coincidencias para tu búsqueda.' : 'Aún no tienes clientes. Agrega el primero con "+ Nuevo cliente".'}
                        </div>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {customers.data.map((customer) => (
                                <li key={customer.id}>
                                    <Link
                                        href={`/customers/${customer.id}`}
                                        className="flex flex-col gap-1 p-4 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <div className="min-w-0">
                                            <div className="truncate font-semibold text-slate-900">{customer.name}</div>
                                            <div className="text-xs text-slate-500">
                                                {docLabel[customer.doc_type] ?? 'Doc.'} {customer.doc_number}
                                                {customer.phone && <span> · {customer.phone}</span>}
                                                {customer.email && <span> · {customer.email}</span>}
                                            </div>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-2 text-xs">
                                            {customer.owes && (
                                                <span className="rounded-full bg-amber-100 px-2 py-0.5 font-medium text-amber-800">Tiene deuda</span>
                                            )}
                                            <span className="text-slate-500">
                                                {customer.invoices_count} {customer.invoices_count === 1 ? 'comprobante' : 'comprobantes'}
                                            </span>
                                            <span className="text-slate-400" aria-hidden>
                                                ›
                                            </span>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>

                <Pagination page={customers} noun="clientes" labels={['← Anterior', 'Siguiente →']} />
            </div>
        </AppLayout>
    );
}
