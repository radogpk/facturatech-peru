import { FormErrors } from '@/components/FormErrors';
import { InviteLinkCard } from '@/components/InviteLinkCard';
import { SunatStatusBadge } from '@/components/SunatStatusBadge';
import AppLayout from '@/layouts/AppLayout';
import { formatPen } from '@/lib/tax';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent } from 'react';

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
    totals: { companies: number; active: number; ready: number; month_count: number; month_total: number };
};

const formatDateTime = (value: string | null) => (value ? new Date(value).toLocaleString('es-PE') : '—');

function Stat({ label, value, hint }: { label: string; value: string | number; hint?: string }) {
    return (
        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
            <div className="text-xs font-medium tracking-wide text-slate-500 uppercase">{label}</div>
            <div className="mt-2 text-2xl font-bold text-slate-900">{value}</div>
            {hint && <div className="mt-1 text-xs text-slate-500">{hint}</div>}
        </div>
    );
}

export default function PlatformIndex({ companies, attention, pendingOwners, inviteLink, health, totals }: Props) {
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

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat label="Comercios" value={totals.companies} hint={`${totals.active} activos`} />
                    <Stat label="Listos para emitir" value={totals.ready} hint="Con certificado y usuario SOL" />
                    <Stat label="Comprobantes del mes" value={totals.month_count} />
                    <Stat label="Ventas del mes" value={formatPen(totals.month_total)} hint="Facturas y boletas" />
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
                                        {!company.is_active && company.suspended_reason && (
                                            <div className="text-xs text-red-700">Motivo: {company.suspended_reason}</div>
                                        )}
                                    </div>
                                    <div className="flex shrink-0 gap-2 self-start lg:self-auto">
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
