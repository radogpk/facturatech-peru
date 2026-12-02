import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { ServiceOrder } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

const statusLabels: Record<ServiceOrder['status'], string> = {
    received: 'Recibido',
    diagnosing: 'En diagnóstico',
    waiting_parts: 'Esperando repuestos',
    ready: 'Listo',
    delivered: 'Entregado',
    cancelled: 'Cancelado',
};

export default function ServiceOrdersIndex({ orders }: { orders: ServiceOrder[] }) {
    const [diagnoses, setDiagnoses] = useState<Record<number, string>>({});

    const handleStatusChange = (order: ServiceOrder, nextStatus: ServiceOrder['status']) => {
        router.patch(
            `/service-orders/${order.id}/status`,
            {
                status: nextStatus,
                diagnosis: diagnoses[order.id] ?? order.diagnosis ?? '',
            },
            { preserveScroll: true },
        );
    };

    const handleSaveDiagnosis = (order: ServiceOrder) => {
        router.patch(
            `/service-orders/${order.id}/status`,
            {
                status: order.status,
                diagnosis: diagnoses[order.id] ?? order.diagnosis ?? '',
            },
            { preserveScroll: true },
        );
    };

    return (
        <AppLayout>
            <Head title="Órdenes Tech" />
            <div className="space-y-4">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Órdenes de Servicio Técnico</h1>
                        <p className="text-sm text-slate-600">Recepción de equipos, diagnóstico y entrega</p>
                    </div>
                    <Link
                        href="/service-orders/create"
                        className="rounded-lg bg-slate-900 px-4 py-2 text-center text-sm font-semibold text-white hover:bg-slate-800"
                    >
                        + Nueva Orden Tech
                    </Link>
                </div>

                <div className="space-y-3">
                    {orders.length === 0 ? (
                        <div className="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
                            No hay órdenes de servicio registradas.
                        </div>
                    ) : (
                        orders.map((order) => (
                            <div key={order.id} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-bold text-slate-900">{order.code}</span>
                                            <span className="rounded-full bg-slate-100 px-2.5 py-0.5 text-xs font-medium text-slate-700">
                                                {statusLabels[order.status] ?? order.status}
                                            </span>
                                        </div>
                                        <div className="text-sm font-medium text-slate-800">
                                            {order.device_type} · {order.brand_model} {order.serial_number ? `(S/N: ${order.serial_number})` : ''}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            Cliente: {order.customer?.name} · Estimado: {formatPen(order.estimated_total)}
                                        </div>
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        <select
                                            value={order.status}
                                            onChange={(e) => handleStatusChange(order, e.target.value as ServiceOrder['status'])}
                                            className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium"
                                        >
                                            {Object.entries(statusLabels).map(([val, label]) => (
                                                <option key={val} value={val}>
                                                    {label}
                                                </option>
                                            ))}
                                        </select>
                                        <Link
                                            href={`/quotations/create?service_order_id=${order.id}`}
                                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                        >
                                            Cotizar
                                        </Link>
                                    </div>
                                </div>

                                <div className="grid gap-2 text-xs text-slate-600 sm:grid-cols-2">
                                    <div>
                                        <span className="font-semibold text-slate-700">Falla reportada:</span> {order.problem_description}
                                    </div>
                                    <div className="flex gap-2">
                                        <input
                                            type="text"
                                            value={diagnoses[order.id] ?? order.diagnosis ?? ''}
                                            onChange={(e) => setDiagnoses((prev) => ({ ...prev, [order.id]: e.target.value }))}
                                            placeholder="Diagnóstico técnico..."
                                            className="w-full rounded-md border border-slate-200 px-2.5 py-1 text-xs"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => handleSaveDiagnosis(order)}
                                            className="shrink-0 rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                        >
                                            Guardar diagnóstico
                                        </button>
                                    </div>
                                </div>
                            </div>
                        ))
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
