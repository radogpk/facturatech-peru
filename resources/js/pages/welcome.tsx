import { type SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/react';

export default function Welcome() {
    const { auth, canRegister } = usePage<SharedData>().props;

    return (
        <>
            <Head title="FacturaTech Perú — Facturación Electrónica SUNAT" />
            <div className="min-h-screen bg-slate-50 text-slate-900">
                <header className="border-b border-slate-200 bg-white">
                    <div className="mx-auto flex max-w-5xl items-center justify-between px-4 py-4">
                        <div className="flex items-center gap-2">
                            <span className="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-slate-900 text-sm font-bold text-white">
                                FT
                            </span>
                            <div>
                                <div className="text-sm font-bold text-slate-900">FacturaTech Perú</div>
                                <div className="text-[11px] text-slate-500">Facturación Electrónica SUNAT UBL 2.1</div>
                            </div>
                        </div>

                        <nav className="flex items-center gap-2">
                            {auth.user ? (
                                <Link
                                    href={route('dashboard')}
                                    className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                                >
                                    Ir al Panel
                                </Link>
                            ) : (
                                <>
                                    <Link
                                        href={route('login')}
                                        className="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"
                                    >
                                        Iniciar sesión
                                    </Link>
                                    {canRegister && (
                                        <Link
                                            href={route('register')}
                                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
                                        >
                                            Crear cuenta
                                        </Link>
                                    )}
                                </>
                            )}
                        </nav>
                    </div>
                </header>

                <main className="mx-auto max-w-5xl px-4 py-12 sm:py-16">
                    <div className="grid gap-10 lg:grid-cols-12 lg:items-center">
                        <div className="space-y-5 lg:col-span-7">
                            <span className="inline-flex rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">
                                Optimizado para tiendas de cómputo y soporte técnico
                            </span>
                            <h1 className="text-3xl font-extrabold tracking-tight text-slate-900 sm:text-4xl">
                                Emite Facturas, Boletas y Cotizaciones desde celular, tablet o PC.
                            </h1>
                            <p className="text-base leading-relaxed text-slate-600">
                                Firma XML UBL 2.1 al instante con tu propio Certificado Digital (CDT), entrega el comprobante por WhatsApp o PDF A4 en
                                menos de un segundo y respalda cada envío ante caídas de SUNAT.
                            </p>

                            <div className="flex flex-wrap gap-3 pt-2">
                                {auth.user ? (
                                    <Link
                                        href={route('dashboard')}
                                        className="rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white hover:bg-emerald-700"
                                    >
                                        Abrir Panel Principal →
                                    </Link>
                                ) : (
                                    <>
                                        {canRegister && (
                                            <Link
                                                href={route('register')}
                                                className="rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white hover:bg-emerald-700"
                                            >
                                                Configurar mi empresa →
                                            </Link>
                                        )}
                                        <Link
                                            href={route('login')}
                                            className={
                                                canRegister
                                                    ? 'rounded-lg border border-slate-300 bg-white px-5 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50'
                                                    : 'rounded-lg bg-emerald-600 px-5 py-3 text-sm font-semibold text-white hover:bg-emerald-700'
                                            }
                                        >
                                            {canRegister ? 'Ya tengo cuenta' : 'Ingresar a mi empresa →'}
                                        </Link>
                                    </>
                                )}
                            </div>
                        </div>

                        <div className="space-y-3 rounded-2xl border border-slate-200 bg-white p-6 shadow-xs lg:col-span-5">
                            <h2 className="text-sm font-bold tracking-wide text-slate-900 uppercase">Listo para operar en Perú</h2>
                            <ul className="space-y-3 text-sm text-slate-600">
                                <li className="flex items-start gap-2.5">
                                    <span className="mt-0.5 font-bold text-emerald-600">✓</span>
                                    <span>
                                        <strong className="text-slate-900">CPE completos:</strong> Facturas (01), Boletas (03) y Notas de Crédito (07)
                                        con QR oficial SUNAT.
                                    </span>
                                </li>
                                <li className="flex items-start gap-2.5">
                                    <span className="mt-0.5 font-bold text-emerald-600">✓</span>
                                    <span>
                                        <strong className="text-slate-900">Detracciones automáticas:</strong> Regla SPOT 12% (Cód. 020 / Op. 1001) en
                                        servicios técnicos mayores a S/ 700.
                                    </span>
                                </li>
                                <li className="flex items-start gap-2.5">
                                    <span className="mt-0.5 font-bold text-emerald-600">✓</span>
                                    <span>
                                        <strong className="text-slate-900">Recepción técnica y cotizaciones:</strong> Ordenes de servicio OS-XXXX y
                                        cotizaciones COT-XXXX convertibles a CPE en 1 clic.
                                    </span>
                                </li>
                                <li className="flex items-start gap-2.5">
                                    <span className="mt-0.5 font-bold text-emerald-600">✓</span>
                                    <span>
                                        <strong className="text-slate-900">Resiliencia ante SUNAT:</strong> Reintentos en segundo plano y recuperación
                                        automática de CDR ante error 1033.
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </main>
            </div>
        </>
    );
}
