import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatMoney } from '@/lib/tax';
import { Invoice } from '@/types';
import { Head, Link } from '@inertiajs/react';

type SetupStep = { key: 'company' | 'credentials' | 'test_invoice' | 'production'; done: boolean };

const SETUP_COPY: Record<SetupStep['key'], { title: string; hint: string; href: string; action: string }> = {
    company: {
        title: 'Registra tu empresa',
        hint: 'RUC, razón social y dirección fiscal tal como figuran en SUNAT.',
        href: '/settings/company',
        action: 'Registrar',
    },
    credentials: {
        title: 'Sube tu certificado digital y usuario SOL',
        hint: 'Con ellos se firman y envían tus comprobantes. Usa un usuario SOL secundario solo para facturación.',
        href: '/settings/company',
        action: 'Configurar',
    },
    test_invoice: {
        title: 'Emite una boleta de prueba en beta',
        hint: 'En modo beta SUNAT valida el comprobante sin que tenga valor legal.',
        href: '/invoices/create',
        action: 'Emitir prueba',
    },
    production: {
        title: 'Pasa a producción',
        hint: 'Cambia el entorno SUNAT a producción cuando la prueba salga aceptada.',
        href: '/settings/company',
        action: 'Cambiar',
    },
};

interface DashboardProps {
    counters: {
        pending_send: number;
        alert_over_48h: number;
        rejected: number;
    };
    cdtExpiringSoon: boolean;
    cdtExpiresAt: string | null;
    plan?: { used: number; quota: number } | null;
    setup?: SetupStep[] | null;
    recentInvoices: Invoice[];
}

export default function Dashboard({ counters, cdtExpiringSoon, cdtExpiresAt, plan = null, setup = null, recentInvoices }: DashboardProps) {
    const nextStep = setup?.find((step) => !step.done)?.key;
    const planPercent = plan ? Math.min(100, Math.round((plan.used / plan.quota) * 100)) : 0;
    return (
        <AppLayout>
            <Head title="Dashboard" />
            <div className="space-y-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold text-slate-900">Panel SUNAT & Operación</h1>
                        <p className="text-sm text-slate-600">Estado en tiempo real de envíos CPE y servicio técnico</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Link
                            href="/invoices/create"
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                        >
                            + Nueva Factura / Boleta
                        </Link>
                        <Link
                            href="/quotations/create"
                            className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                        >
                            + Cotizar
                        </Link>
                        <Link
                            href="/service-orders/create"
                            className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                        >
                            + Orden Tech
                        </Link>
                    </div>
                </div>

                {setup && (
                    <section className="rounded-xl border border-blue-200 bg-white p-5 shadow-xs" aria-labelledby="setup-title">
                        <h2 id="setup-title" className="text-sm font-semibold text-slate-900">
                            Primeros pasos ({setup.filter((step) => step.done).length} de {setup.length})
                        </h2>
                        <ol className="mt-3 space-y-3">
                            {setup.map((step, index) => {
                                const copy = SETUP_COPY[step.key];
                                const isNext = step.key === nextStep;
                                return (
                                    <li key={step.key} className="flex items-start gap-3">
                                        <span
                                            className={`mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold ${
                                                step.done
                                                    ? 'bg-emerald-600 text-white'
                                                    : isNext
                                                      ? 'bg-blue-600 text-white'
                                                      : 'bg-slate-100 text-slate-500'
                                            }`}
                                            aria-hidden="true"
                                        >
                                            {step.done ? '✓' : index + 1}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <div className={`text-sm font-medium ${step.done ? 'text-slate-500 line-through' : 'text-slate-900'}`}>
                                                {copy.title}
                                                <span className="sr-only">{step.done ? ' (hecho)' : ' (pendiente)'}</span>
                                            </div>
                                            {!step.done && <p className="text-xs text-slate-600">{copy.hint}</p>}
                                        </div>
                                        {isNext && (
                                            <Link
                                                href={copy.href}
                                                className="shrink-0 rounded-md bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700"
                                            >
                                                {copy.action}
                                            </Link>
                                        )}
                                    </li>
                                );
                            })}
                        </ol>
                    </section>
                )}

                {cdtExpiringSoon && (
                    <div className="flex flex-col justify-between gap-2 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 sm:flex-row sm:items-center">
                        <div>
                            <span className="font-semibold">Certificado Digital (CDT) próximo a vencer:</span>{' '}
                            {cdtExpiresAt ? `vence el ${cdtExpiresAt}.` : 'actualízalo para evitar interrupciones.'}
                        </div>
                        <Link href="/settings/company" className="shrink-0 font-semibold text-amber-950 underline underline-offset-2">
                            Renovar en Empresa / CDT
                        </Link>
                    </div>
                )}

                {plan && (
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                        <div className="flex items-center justify-between text-sm">
                            <span className="font-semibold text-slate-900">Uso de tu plan este mes</span>
                            <span className={planPercent >= 90 ? 'font-semibold text-red-700' : 'text-slate-700'}>
                                {plan.used} de {plan.quota} facturas y boletas
                            </span>
                        </div>
                        <div
                            className="mt-2 h-2 overflow-hidden rounded-full bg-slate-100"
                            role="progressbar"
                            aria-valuemin={0}
                            aria-valuemax={plan.quota}
                            aria-valuenow={plan.used}
                        >
                            <div
                                className={`h-full rounded-full ${planPercent >= 90 ? 'bg-red-500' : planPercent >= 75 ? 'bg-amber-500' : 'bg-emerald-500'}`}
                                style={{ width: `${planPercent}%` }}
                            />
                        </div>
                        {planPercent >= 90 && (
                            <p className="mt-2 text-xs text-red-700">
                                Estás por llegar al límite. Al alcanzarlo no podrás emitir hasta el próximo mes: contacta a tu proveedor para
                                ampliarlo.
                            </p>
                        )}
                    </div>
                )}

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="rounded-xl border border-amber-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-amber-700 uppercase">Pendientes de envío</div>
                        <div className="mt-2 text-3xl font-bold text-slate-900">{counters.pending_send}</div>
                        <div className="mt-1 text-xs text-slate-500">En cola o recuperando CDR</div>
                    </div>

                    <div className="rounded-xl border border-orange-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-orange-700 uppercase">Alerta +48 horas</div>
                        <div className="mt-2 text-3xl font-bold text-orange-700">{counters.alert_over_48h}</div>
                        <div className="mt-1 text-xs text-slate-500">Cerca al vencimiento de plazo SUNAT</div>
                    </div>

                    <div className="rounded-xl border border-red-200 bg-white p-4 shadow-xs">
                        <div className="text-xs font-medium tracking-wide text-red-700 uppercase">Rechazados / Vencidos</div>
                        <div className="mt-2 text-3xl font-bold text-red-700">{counters.rejected}</div>
                        <div className="mt-1 text-xs text-slate-500">Requieren corrección manual</div>
                    </div>
                </div>

                <div className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3">
                        <h2 className="text-sm font-semibold text-slate-900">Últimos comprobantes emitidos</h2>
                        <Link href="/invoices" className="text-xs font-medium text-blue-700 hover:underline">
                            Ver todos
                        </Link>
                    </div>

                    {recentInvoices.length === 0 ? (
                        <div className="p-6 text-center text-sm text-slate-500">
                            Aún no hay comprobantes emitidos.{' '}
                            <Link href="/invoices/create" className="font-medium text-blue-700 hover:underline">
                                Emitir el primero
                            </Link>
                        </div>
                    ) : (
                        <div className="divide-y divide-slate-100">
                            {recentInvoices.map((invoice) => (
                                <Link
                                    key={invoice.id}
                                    href={`/invoices/${invoice.id}`}
                                    className="flex flex-col gap-2 px-4 py-3 hover:bg-slate-50 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div>
                                        <div className="font-medium text-slate-900">
                                            {invoice.series}-{String(invoice.number).padStart(6, '0')}
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            {invoice.customer?.name ?? 'Cliente'} · {invoice.issue_date}
                                        </div>
                                    </div>
                                    <div className="flex items-center justify-between gap-3 sm:justify-end">
                                        <SunatStatusBadge status={invoice.sunat_status} env={invoice.sunat_env} />
                                        <span className="text-sm font-semibold text-slate-900">{formatMoney(invoice.total, invoice.currency)}</span>
                                    </div>
                                </Link>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
