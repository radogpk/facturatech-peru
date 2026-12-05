import { FormErrors } from '@/components/FormErrors';
import { InviteLinkCard } from '@/components/InviteLinkCard';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { SubscriptionState } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type CompanyRow = {
    id: number;
    ruc: string;
    razon_social: string;
    sunat_env: string;
    ready_to_issue: boolean;
    cdt_expires_at: string | null;
    cdt_expiring_soon: boolean;
    is_active: boolean;
    monthly_quota: number | null;
    month_billable: number;
    suspended_reason: string | null;
    users_count: number;
    active_tokens: number;
    month_count: number;
    month_total: number;
    pending_count: number;
    problem_count: number;
    last_issued_at: string | null;
    subscription: SubscriptionState & {
        plan_price: number | null;
        billing_months: number | null;
        payments: Payment[];
    };
};

type Payment = {
    id: number;
    amount: number;
    paid_at: string;
    period_from: string;
    period_to: string;
    method: string;
    reference: string | null;
};

type AttentionRow = {
    id: number;
    company: string | null;
    ruc: string | null;
    document_number: string;
    total: number;
    sunat_status: string;
    sunat_code: string | null;
    sunat_message: string | null;
    sunat_deadline_at: string | null;
    retry_count: number;
};

type HealthCheck = { key: string; label: string; status: 'ok' | 'warn' | 'fail'; detail: string };

const HEALTH_STYLE: Record<HealthCheck['status'], { dot: string; text: string }> = {
    ok: { dot: 'bg-emerald-500', text: 'Bien' },
    warn: { dot: 'bg-amber-500', text: 'Aviso' },
    fail: { dot: 'bg-red-600', text: 'Falla' },
};

type PendingOwner = { id: number; name: string; email: string; invited_at: string | null };

type Props = {
    companies: CompanyRow[];
    attention: AttentionRow[];
    pendingOwners: PendingOwner[];
    health: HealthCheck[];
    inviteLink?: { email: string; url: string } | null;
    totals: {
        companies: number;
        active: number;
        ready: number;
        month_count: number;
        month_total: number;
        due_soon: number;
        expired: number;
        year_revenue: number;
    };
    paymentMethods: Record<string, string>;
    monthOptions: number[];
};

const formatDateTime = (value: string | null) => (value ? new Date(value).toLocaleString('es-PE') : '—');

const formatDay = (value: string | null) => (value ? new Date(`${value}T12:00:00`).toLocaleDateString('es-PE') : '—');

const todayIso = () => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
};

function SubscriptionBadge({ subscription }: { subscription: CompanyRow['subscription'] }) {
    if (subscription.status === 'none') {
        return <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">Sin pagos registrados</span>;
    }
    const style = {
        active: 'bg-emerald-50 text-emerald-700',
        due_soon: 'bg-amber-100 text-amber-800',
        expired: 'bg-red-100 text-red-800',
    }[subscription.status];
    const days = subscription.days_left ?? 0;
    const text =
        subscription.status === 'expired'
            ? `Venció hace ${Math.abs(days)} ${Math.abs(days) === 1 ? 'día' : 'días'}`
            : subscription.status === 'due_soon'
              ? days === 0
                  ? 'Vence hoy'
                  : `Vence en ${days} ${days === 1 ? 'día' : 'días'}`
              : `Al día hasta ${formatDay(subscription.paid_until)}`;

    return <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${style}`}>{text}</span>;
}

function PaymentsPanel({ company, methods, monthOptions }: { company: CompanyRow; methods: Record<string, string>; monthOptions: number[] }) {
    const form = useForm({
        amount: company.subscription.plan_price !== null ? String(company.subscription.plan_price) : '',
        months: String(company.subscription.billing_months ?? 12),
        method: 'yape',
        reference: '',
        paid_at: todayIso(),
    });
    const field = 'w-full rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/platform/companies/${company.id}/payments`, { preserveScroll: true, onSuccess: () => form.reset('reference') });
    };

    const remove = (payment: Payment) => {
        if (window.confirm(`¿Anular el pago de ${formatPen(payment.amount)} del ${formatDay(payment.paid_at)}? El periodo pagado se recalcula.`)) {
            router.delete(`/platform/companies/${company.id}/payments/${payment.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
            <form onSubmit={submit} className="grid gap-2 sm:grid-cols-6 sm:items-end">
                <label className="text-xs font-medium text-slate-700">
                    Monto (S/)
                    <input
                        type="number"
                        min="0"
                        step="0.01"
                        value={form.data.amount}
                        onChange={(e) => form.setData('amount', e.target.value)}
                        className={field}
                        required
                    />
                </label>
                <label className="text-xs font-medium text-slate-700">
                    Periodo
                    <select value={form.data.months} onChange={(e) => form.setData('months', e.target.value)} className={field}>
                        {monthOptions.map((months) => (
                            <option key={months} value={months}>
                                {months === 12 ? '1 año' : months === 24 ? '2 años' : `${months} ${months === 1 ? 'mes' : 'meses'}`}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-xs font-medium text-slate-700">
                    Medio
                    <select value={form.data.method} onChange={(e) => form.setData('method', e.target.value)} className={field}>
                        {Object.entries(methods).map(([key, label]) => (
                            <option key={key} value={key}>
                                {label}
                            </option>
                        ))}
                    </select>
                </label>
                <label className="text-xs font-medium text-slate-700">
                    Fecha de pago
                    <input
                        type="date"
                        max={todayIso()}
                        value={form.data.paid_at}
                        onChange={(e) => form.setData('paid_at', e.target.value)}
                        className={field}
                        required
                    />
                </label>
                <label className="text-xs font-medium text-slate-700">
                    N.º operación
                    <input
                        type="text"
                        maxLength={100}
                        value={form.data.reference}
                        onChange={(e) => form.setData('reference', e.target.value)}
                        className={field}
                        placeholder="Opcional"
                    />
                </label>
                <button
                    type="submit"
                    disabled={form.processing}
                    className="rounded-md bg-slate-900 px-3 py-2 text-xs font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                >
                    Registrar pago
                </button>
            </form>
            <FormErrors errors={form.errors} />
            <p className="text-xs text-slate-500">
                Si paga antes de vencer, el nuevo periodo empieza al terminar el actual; si ya venció, empieza en la fecha de pago.
            </p>
            {company.subscription.payments.length > 0 && (
                <ul className="divide-y divide-slate-200 rounded-md border border-slate-200 bg-white text-xs">
                    {company.subscription.payments.map((payment) => (
                        <li key={payment.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <span className="text-slate-700">
                                <strong className="text-slate-900">{formatPen(payment.amount)}</strong> · {payment.method} · pagado el{' '}
                                {formatDay(payment.paid_at)} · cubre {formatDay(payment.period_from)} a {formatDay(payment.period_to)}
                                {payment.reference && <> · op. {payment.reference}</>}
                            </span>
                            <button type="button" onClick={() => remove(payment)} className="font-medium text-red-700 hover:underline">
                                Anular
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

function Stat({ label, value, hint }: { label: string; value: string | number; hint?: string }) {
    return (
        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">{label}</div>
            <div className="mt-2 text-2xl font-bold text-slate-900">{value}</div>
            {hint && <div className="mt-1 text-xs text-slate-500">{hint}</div>}
        </div>
    );
}

export default function PlatformIndex({ companies, attention, pendingOwners, inviteLink, health, totals, paymentMethods, monthOptions }: Props) {
    const [paymentsFor, setPaymentsFor] = useState<number | null>(null);
    const failing = health.filter((check) => check.status !== 'ok').length;
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const inviteForm = useForm({ name: '', email: '' });

    const inviteOwner = (e: FormEvent) => {
        e.preventDefault();
        inviteForm.post('/platform/invitations', { preserveScroll: true, onSuccess: () => inviteForm.reset() });
    };

    const resendInvite = (owner: PendingOwner) => {
        router.post(`/platform/invitations/${owner.id}/resend`, {}, { preserveScroll: true });
    };

    const cancelInvite = (owner: PendingOwner) => {
        if (window.confirm(`¿Cancelar la invitación de ${owner.email}? El enlace dejará de funcionar.`)) {
            router.delete(`/platform/invitations/${owner.id}`, { preserveScroll: true });
        }
    };

    const suspend = (company: CompanyRow) => {
        const reason = window.prompt(`Motivo de la suspensión de ${company.razon_social} (lo verá el comercio):`, 'Pago pendiente');
        if (reason && reason.trim() !== '') {
            router.post(`/platform/companies/${company.id}/suspend`, { reason: reason.trim() }, { preserveScroll: true });
        }
    };

    const reactivate = (company: CompanyRow) => {
        router.post(`/platform/companies/${company.id}/reactivate`, {}, { preserveScroll: true });
    };

    const changeQuota = (company: CompanyRow) => {
        const answer = window.prompt(
            `Facturas y boletas por mes para ${company.razon_social} (deja vacío para sin límite):`,
            company.monthly_quota ? String(company.monthly_quota) : '',
        );
        if (answer === null) {
            return;
        }
        const trimmed = answer.trim();
        router.post(`/platform/companies/${company.id}/quota`, { monthly_quota: trimmed === '' ? null : Number(trimmed) }, { preserveScroll: true });
    };

    return (
        <AppLayout>
            <Head title="Plataforma" />
            <div className="space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Plataforma</h1>
                    <p className="text-sm text-slate-600">Todos tus comercios, su uso del mes y los comprobantes que necesitan ayuda.</p>
                </div>

                <FormErrors errors={errors} />

                <section
                    className={`rounded-xl border bg-white shadow-xs ${health.some((check) => check.status === 'fail') ? 'border-red-300' : 'border-slate-200'}`}
                    aria-labelledby="health-title"
                >
                    <div className="border-b border-slate-200 px-4 py-3">
                        <h2 id="health-title" className="text-sm font-semibold text-slate-900">
                            Estado del sistema {failing === 0 ? '· todo en orden' : `· ${failing} por revisar`}
                        </h2>
                        <p className="text-xs text-slate-500">Lo que envía tus comprobantes a SUNAT. En consola: php artisan system:check</p>
                    </div>
                    <ul className="divide-y divide-slate-100">
                        {health.map((check) => (
                            <li key={check.key} className="flex items-start gap-3 px-4 py-2.5 text-sm">
                                <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${HEALTH_STYLE[check.status].dot}`} aria-hidden="true" />
                                <div className="min-w-0 flex-1">
                                    <span className="font-medium text-slate-900">{check.label}</span>
                                    <span className="sr-only"> ({HEALTH_STYLE[check.status].text})</span>
                                    <p className={`text-xs ${check.status === 'fail' ? 'text-red-700' : 'text-slate-600'}`}>{check.detail}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <Stat label="Comercios" value={totals.companies} hint={`${totals.active} activos`} />
                    <Stat label="Listos para emitir" value={totals.ready} hint="Con certificado y usuario SOL" />
                    <Stat label="Comprobantes del mes" value={totals.month_count} />
                    <Stat label="Ventas del mes" value={formatPen(totals.month_total)} hint="Facturas y boletas" />
                    <Stat
                        label="Tus cobros (12 meses)"
                        value={formatPen(totals.year_revenue)}
                        hint={`${totals.due_soon} por vencer · ${totals.expired} vencidos`}
                    />
                </div>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="border-b border-slate-200 px-4 py-3">
                        <h2 className="text-sm font-semibold text-slate-900">Requieren atención ({attention.length})</h2>
                        <p className="text-xs text-slate-500">
                            Rechazados o vencidos en los últimos 30 días, y pendientes que vencen en menos de 24 h.
                        </p>
                    </div>
                    {attention.length === 0 ? (
                        <p className="p-6 text-center text-sm text-slate-500">Todo en orden: no hay comprobantes con problemas.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {attention.map((row) => (
                                <li key={row.id} className="flex flex-col gap-1 px-4 py-3 text-sm sm:flex-row sm:items-start sm:justify-between">
                                    <div className="min-w-0">
                                        <div className="font-medium text-slate-900">
                                            {row.document_number} · {row.company ?? '—'}{' '}
                                            <span className="text-xs font-normal text-slate-500">RUC {row.ruc}</span>
                                        </div>
                                        <div className="text-xs text-slate-600">
                                            {row.sunat_code ? `[${row.sunat_code}] ` : ''}
                                            {row.sunat_message ?? 'Sin respuesta de SUNAT todavía'} · {row.retry_count} reintentos · plazo{' '}
                                            {formatDateTime(row.sunat_deadline_at)}
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 items-center gap-3">
                                        <SunatStatusBadge status={row.sunat_status} />
                                        <span className="font-semibold text-slate-900">{formatPen(row.total)}</span>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {inviteLink && (
                    <InviteLinkCard
                        key={inviteLink.url}
                        email={inviteLink.email}
                        url={inviteLink.url}
                        whatsappMessage="Ya tienes acceso para emitir tus boletas y facturas electrónicas. Crea tu contraseña aquí y luego registra tu empresa:"
                    />
                )}

                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <div>
                        <h2 className="text-sm font-semibold text-slate-900">Invitar un comercio nuevo</h2>
                        <p className="text-xs text-slate-500">
                            El dueño recibe un enlace para crear su contraseña. Al entrar registra su empresa: RUC, certificado digital y usuario SOL.
                        </p>
                    </div>
                    <form onSubmit={inviteOwner} className="space-y-3">
                        <FormErrors errors={inviteForm.errors} />
                        <div className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                            <div>
                                <label htmlFor="owner-name" className="mb-1 block text-xs font-medium text-slate-700">
                                    Nombre del dueño
                                </label>
                                <input
                                    id="owner-name"
                                    type="text"
                                    value={inviteForm.data.name}
                                    onChange={(e) => inviteForm.setData('name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                    required
                                />
                            </div>
                            <div>
                                <label htmlFor="owner-email" className="mb-1 block text-xs font-medium text-slate-700">
                                    Correo
                                </label>
                                <input
                                    id="owner-email"
                                    type="email"
                                    value={inviteForm.data.email}
                                    onChange={(e) => inviteForm.setData('email', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                    required
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={inviteForm.processing}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                Invitar
                            </button>
                        </div>
                    </form>

                    {pendingOwners.length > 0 && (
                        <div className="border-t border-slate-100 pt-3">
                            <h3 className="text-xs font-semibold tracking-wide text-slate-500 uppercase">
                                Aún sin empresa registrada ({pendingOwners.length})
                            </h3>
                            <ul className="mt-2 divide-y divide-slate-100">
                                {pendingOwners.map((owner) => (
                                    <li key={owner.id} className="flex flex-col gap-2 py-2 text-sm sm:flex-row sm:items-center sm:justify-between">
                                        <div className="min-w-0">
                                            <div className="font-medium text-slate-900">{owner.name}</div>
                                            <div className="truncate text-xs text-slate-500">
                                                {owner.email} · invitado {formatDateTime(owner.invited_at)}
                                            </div>
                                        </div>
                                        <div className="flex shrink-0 gap-2">
                                            <button
                                                type="button"
                                                onClick={() => resendInvite(owner)}
                                                className="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                            >
                                                Nuevo enlace
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => cancelInvite(owner)}
                                                className="rounded-md border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50"
                                            >
                                                Cancelar
                                            </button>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </section>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="border-b border-slate-200 px-4 py-3">
                        <h2 className="text-sm font-semibold text-slate-900">Comercios</h2>
                    </div>
                    {companies.length === 0 ? (
                        <p className="p-6 text-center text-sm text-slate-500">Aún no hay comercios. Invita al primero con el formulario de arriba.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {companies.map((company) => (
                                <li key={company.id} className="flex flex-col gap-3 px-4 py-3 text-sm lg:flex-row lg:items-center lg:justify-between">
                                    <div className="min-w-0 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium text-slate-900">{company.razon_social}</span>
                                            <span className="text-xs text-slate-500">RUC {company.ruc}</span>
                                            {!company.is_active && (
                                                <span className="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">
                                                    Suspendida
                                                </span>
                                            )}
                                            {company.sunat_env !== 'prod' && (
                                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">Beta</span>
                                            )}
                                            {!company.ready_to_issue && (
                                                <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                                    Configuración incompleta
                                                </span>
                                            )}
                                            {company.cdt_expiring_soon && (
                                                <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">
                                                    CDT vence {company.cdt_expires_at}
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-xs text-slate-600">
                                            {company.month_count} comprobantes este mes · {formatPen(company.month_total)} · {company.pending_count}{' '}
                                            pendientes · {company.problem_count} con problemas · {company.users_count} usuarios ·{' '}
                                            {company.active_tokens} tokens API · último {formatDateTime(company.last_issued_at)}
                                        </div>
                                        <div className="text-xs text-slate-600">
                                            Plan:{' '}
                                            {company.monthly_quota
                                                ? `${company.month_billable} de ${company.monthly_quota} facturas/boletas este mes`
                                                : `sin límite (${company.month_billable} facturas/boletas este mes)`}
                                        </div>
                                        <div className="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                                            Suscripción: <SubscriptionBadge subscription={company.subscription} />
                                            {company.subscription.plan_price !== null && (
                                                <span>
                                                    {formatPen(company.subscription.plan_price)} por {company.subscription.billing_months}{' '}
                                                    {company.subscription.billing_months === 1 ? 'mes' : 'meses'}
                                                </span>
                                            )}
                                        </div>
                                        {paymentsFor === company.id && (
                                            <PaymentsPanel company={company} methods={paymentMethods} monthOptions={monthOptions} />
                                        )}
                                        {!company.is_active && company.suspended_reason && (
                                            <div className="text-xs text-red-700">Motivo: {company.suspended_reason}</div>
                                        )}
                                    </div>
                                    <div className="flex shrink-0 flex-wrap gap-2 self-start lg:self-auto">
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/platform/companies/${company.id}/support`)}
                                            title="Ver su cuenta tal como la ve el comercio, sin poder cambiar nada"
                                            className="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Ver cuenta
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setPaymentsFor(paymentsFor === company.id ? null : company.id)}
                                            aria-expanded={paymentsFor === company.id}
                                            className="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Pagos
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => changeQuota(company)}
                                            className="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                        >
                                            Plan
                                        </button>
                                        {company.is_active ? (
                                            <button
                                                type="button"
                                                onClick={() => suspend(company)}
                                                className="rounded-md border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50"
                                            >
                                                Suspender
                                            </button>
                                        ) : (
                                            <button
                                                type="button"
                                                onClick={() => reactivate(company)}
                                                className="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
                                            >
                                                Reactivar
                                            </button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
