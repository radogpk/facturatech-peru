import { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { PropsWithChildren } from 'react';

const formatDate = (value: string | null) => (value ? new Date(`${value}T12:00:00`).toLocaleDateString('es-PE', { dateStyle: 'long' }) : '');

export default function AppLayout({ children }: PropsWithChildren) {
    const { url, props } = usePage<SharedData>();
    const flash = props.flash;

    const navLinkClass = (path: string, exact = false) => {
        const active = exact ? url === path : url.startsWith(path);
        return `rounded-md px-3 py-2 text-sm transition-colors ${
            active ? 'bg-slate-900 font-semibold text-white' : 'text-slate-700 hover:bg-slate-100 hover:text-slate-900'
        }`;
    };

    return (
        <div className="min-h-screen bg-slate-50 pb-20 md:flex md:pb-0">
            <aside className="hidden w-60 shrink-0 border-r border-slate-200 bg-white p-4 md:flex md:flex-col md:justify-between">
                <div className="flex flex-col gap-1.5">
                    <div className="mb-3 px-3 py-1">
                        <div className="text-sm font-bold tracking-tight text-slate-900">FacturaTech Perú</div>
                        <div className="text-xs text-slate-500">{props.auth?.user?.name}</div>
                    </div>
                    <Link href="/dashboard" className={navLinkClass('/dashboard', true)}>
                        Dashboard
                    </Link>
                    <Link href="/invoices/create" className={navLinkClass('/invoices/create', true)}>
                        + Nueva Factura/Boleta
                    </Link>
                    <Link href="/invoices" className={navLinkClass('/invoices', true)}>
                        Comprobantes
                    </Link>
                    <Link href="/receivables" className={navLinkClass('/receivables')}>
                        Por cobrar
                    </Link>
                    <Link href="/quotations" className={navLinkClass('/quotations')}>
                        Cotizaciones
                    </Link>
                    <Link href="/service-orders" className={navLinkClass('/service-orders')}>
                        Órdenes Tech
                    </Link>
                    <Link href="/customers" className={navLinkClass('/customers')}>
                        Clientes
                    </Link>
                    <Link href="/items" className={navLinkClass('/items')}>
                        Catálogo
                    </Link>
                    <Link href="/settings/company" className={navLinkClass('/settings/company')}>
                        Empresa / CDT
                    </Link>
                    {props.auth?.user?.role === 'admin' && props.auth?.user?.company_id && (
                        <>
                            <Link href="/settings/team" className={navLinkClass('/settings/team')}>
                                Equipo
                            </Link>
                            <Link href="/reports/sales" className={navLinkClass('/reports')}>
                                Reporte de ventas
                            </Link>
                            <Link href="/settings/integrations" className={navLinkClass('/settings/integrations')}>
                                Integraciones / API
                            </Link>
                            <Link href="/settings/activity" className={navLinkClass('/settings/activity')}>
                                Actividad
                            </Link>
                        </>
                    )}
                    {props.auth?.user?.is_platform_admin === true && (
                        <Link href="/platform" className={`mt-3 border-t border-slate-200 pt-3 ${navLinkClass('/platform')}`}>
                            Plataforma
                        </Link>
                    )}
                </div>

                <div className="flex flex-col gap-1.5 border-t border-slate-200 pt-3">
                    <Link href="/settings/security" className={navLinkClass('/settings/security')}>
                        Mi cuenta
                    </Link>
                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        className="w-full rounded-md px-3 py-2 text-left text-sm text-slate-600 hover:bg-slate-100 hover:text-slate-900"
                    >
                        Cerrar sesión
                    </Link>
                </div>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex items-center justify-between border-b border-slate-200 bg-white px-4 py-3 md:hidden">
                    <Link href="/dashboard" className="text-sm font-bold text-slate-900">
                        FacturaTech Perú
                    </Link>
                    <div className="flex items-center gap-3 text-xs">
                        {props.auth?.user?.is_platform_admin === true && (
                            <Link href="/platform" className="font-semibold text-slate-900">
                                Plataforma
                            </Link>
                        )}
                        <Link href="/settings/company" className="text-slate-600 hover:text-slate-900">
                            Empresa
                        </Link>
                        <Link href="/settings/security" className="text-slate-600 hover:text-slate-900">
                            Cuenta
                        </Link>
                        <Link href="/logout" method="post" as="button" className="text-slate-500 hover:text-slate-900">
                            Salir
                        </Link>
                    </div>
                </header>

                <main className="flex-1 p-4 md:p-6">
                    {props.support && (
                        <div className="sticky top-0 z-30 mb-4 flex flex-col gap-2 rounded-lg border border-violet-300 bg-violet-50 px-4 py-3 text-sm text-violet-900 shadow-sm sm:flex-row sm:items-center sm:justify-between">
                            <span>
                                <span className="font-semibold">Modo soporte.</span> Ves la cuenta de {props.support.company} como {props.support.as}.
                                Solo lectura · termina en {props.support.minutes_left} min.
                            </span>
                            <button
                                type="button"
                                onClick={() => router.post('/support/stop')}
                                className="shrink-0 rounded-md bg-violet-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-800"
                            >
                                Salir del modo soporte
                            </button>
                        </div>
                    )}
                    {props.companySuspension && (
                        <div className="mb-4 rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900">
                            <span className="font-semibold">Empresa suspendida.</span> No puedes emitir nuevos comprobantes; los ya emitidos se siguen
                            enviando a SUNAT.
                            {props.companySuspension.reason && <> Motivo: {props.companySuspension.reason}.</>} Contacta a tu proveedor para
                            reactivarla.
                        </div>
                    )}
                    {props.subscriptionNotice && props.subscriptionNotice.days_left !== null && (
                        <div
                            className={`mb-4 rounded-lg border px-4 py-3 text-sm ${
                                props.subscriptionNotice.status === 'expired'
                                    ? 'border-red-300 bg-red-50 text-red-900'
                                    : 'border-amber-300 bg-amber-50 text-amber-900'
                            }`}
                        >
                            <span className="font-semibold">
                                {props.subscriptionNotice.status === 'expired'
                                    ? `Tu plan venció el ${formatDate(props.subscriptionNotice.paid_until)}.`
                                    : props.subscriptionNotice.days_left === 0
                                      ? 'Tu plan vence hoy.'
                                      : `Tu plan vence en ${props.subscriptionNotice.days_left} ${props.subscriptionNotice.days_left === 1 ? 'día' : 'días'} (${formatDate(props.subscriptionNotice.paid_until)}).`}
                            </span>{' '}
                            Renuévalo con tu proveedor para seguir emitiendo sin interrupciones.
                        </div>
                    )}
                    {flash?.success && (
                        <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
                            {flash.success}
                        </div>
                    )}
                    {flash?.error && (
                        <div className="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">{flash.error}</div>
                    )}
                    {children}
                </main>
            </div>

            <nav className="fixed inset-x-0 bottom-0 z-20 flex justify-around border-t border-slate-200 bg-white py-2 md:hidden">
                <Link href="/invoices/create" className="text-xs font-semibold text-blue-700">
                    + Facturar
                </Link>
                <Link href="/quotations/create" className="text-xs font-semibold text-slate-700">
                    + Cotizar
                </Link>
                <Link href="/service-orders" className="text-xs font-semibold text-slate-700">
                    Orden Tech
                </Link>
                <Link href="/receivables" className="text-xs font-semibold text-slate-700">
                    Cobrar
                </Link>
                <Link href="/dashboard" className="text-xs text-slate-500">
                    Inicio
                </Link>
            </nav>
        </div>
    );
}
