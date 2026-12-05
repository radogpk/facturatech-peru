import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEventHandler, useState } from 'react';

type Props = {
    twoFactor: {
        enabled: boolean;
        enabled_at: string | null;
        recovery_codes_left: number;
        pending: boolean;
        qr: string | null;
        secret: string | null;
    };
    required: boolean;
    recoveryCodes: string[] | null;
    /** Null where sessions are not kept in the database. */
    sessions: Session[] | null;
};

type Session = { key: string; device: string; mobile: boolean; ip: string | null; last_active: string; current: boolean };

const inputClass = 'w-full rounded-md border border-slate-300 px-3 py-2 text-sm';
const primaryButton = 'rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50';
const secondaryButton =
    'rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50';

function Field({ id, label, children }: { id: string; label: string; children: React.ReactNode }) {
    return (
        <div>
            <label htmlFor={id} className="mb-1 block text-xs font-medium text-slate-700">
                {label}
            </label>
            {children}
        </div>
    );
}

function RecoveryCodes({ codes }: { codes: string[] }) {
    const [copied, setCopied] = useState(false);

    return (
        <section className="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-5">
            <h2 className="text-sm font-semibold text-amber-900">Guarda estos códigos de respaldo ahora</h2>
            <p className="text-sm text-amber-900">
                Si pierdes o cambias tu celular, cada código te deja entrar una sola vez. No se volverán a mostrar: cópialos a un lugar seguro (un
                papel guardado, tu gestor de contraseñas).
            </p>
            <ul className="grid grid-cols-2 gap-2 font-mono text-sm sm:grid-cols-4">
                {codes.map((code) => (
                    <li key={code} className="rounded-md border border-amber-200 bg-white px-2 py-1.5 text-center text-slate-900">
                        {code}
                    </li>
                ))}
            </ul>
            <button
                type="button"
                className={secondaryButton}
                onClick={() => {
                    void navigator.clipboard?.writeText(codes.join('\n'));
                    setCopied(true);
                }}
            >
                {copied ? 'Copiados' : 'Copiar códigos'}
            </button>
        </section>
    );
}

function TwoFactorSection({ twoFactor }: Pick<Props, 'twoFactor'>) {
    const enable = useForm({ password: '' });
    const confirm = useForm({ code: '' });
    const manage = useForm({ password: '' });

    if (twoFactor.enabled) {
        const regenerate: FormEventHandler = (e) => {
            e.preventDefault();
            manage.post('/settings/security/two-factor/recovery-codes', { preserveScroll: true, onSuccess: () => manage.reset() });
        };
        const disable = () => {
            if (window.confirm('¿Desactivar la verificación en dos pasos? Tu cuenta quedará protegida solo por la contraseña.')) {
                manage.delete('/settings/security/two-factor', { preserveScroll: true, onSuccess: () => manage.reset() });
            }
        };

        return (
            <div className="space-y-3">
                <p className="text-sm text-slate-700">
                    <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">Activa</span>{' '}
                    {twoFactor.enabled_at && <>desde el {new Date(twoFactor.enabled_at).toLocaleDateString('es-PE', { dateStyle: 'long' })}. </>}
                    Te quedan <strong>{twoFactor.recovery_codes_left}</strong> códigos de respaldo.
                </p>
                <form onSubmit={regenerate} className="space-y-3">
                    <FormErrors errors={manage.errors} />
                    <Field id="manage-password" label="Tu contraseña (para confirmar)">
                        <input
                            id="manage-password"
                            type="password"
                            autoComplete="current-password"
                            value={manage.data.password}
                            onChange={(e) => manage.setData('password', e.target.value)}
                            className={`${inputClass} sm:max-w-xs`}
                            required
                        />
                    </Field>
                    <div className="flex flex-wrap gap-2">
                        <button type="submit" className={secondaryButton} disabled={manage.processing}>
                            Generar nuevos códigos de respaldo
                        </button>
                        <button
                            type="button"
                            onClick={disable}
                            disabled={manage.processing || manage.data.password === ''}
                            className="rounded-lg border border-red-300 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:opacity-50"
                        >
                            Desactivar
                        </button>
                    </div>
                </form>
            </div>
        );
    }

    if (twoFactor.pending) {
        const submit: FormEventHandler = (e) => {
            e.preventDefault();
            confirm.post('/settings/security/two-factor/confirm', { preserveScroll: true, onFinish: () => confirm.reset() });
        };

        return (
            <div className="space-y-4">
                <ol className="list-decimal space-y-1 pl-5 text-sm text-slate-700">
                    <li>
                        Instala en tu celular <strong>Google Authenticator</strong> o <strong>Microsoft Authenticator</strong> (gratis).
                    </li>
                    <li>En la app toca “+” y escanea este código QR.</li>
                    <li>Escribe abajo el código de 6 dígitos que aparece en la app.</li>
                </ol>
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                    {twoFactor.qr && (
                        <img
                            src={twoFactor.qr}
                            alt="Código QR para tu app de autenticación"
                            className="h-44 w-44 rounded-lg border border-slate-200 bg-white p-2"
                        />
                    )}
                    <div className="text-xs text-slate-600">
                        ¿No puedes escanear? Escribe esta clave en la app:
                        <div className="mt-1 font-mono text-sm break-all text-slate-900">{twoFactor.secret}</div>
                    </div>
                </div>
                <form onSubmit={submit} className="flex flex-wrap items-end gap-2">
                    <div className="w-40">
                        <Field id="confirm-code" label="Código de la app">
                            <input
                                id="confirm-code"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                maxLength={7}
                                value={confirm.data.code}
                                onChange={(e) => confirm.setData('code', e.target.value)}
                                className={`${inputClass} text-center tracking-[0.3em]`}
                                required
                            />
                        </Field>
                    </div>
                    <button type="submit" className={primaryButton} disabled={confirm.processing}>
                        Activar
                    </button>
                    <button
                        type="button"
                        className={secondaryButton}
                        onClick={() => router.delete('/settings/security/two-factor', { preserveScroll: true })}
                    >
                        Cancelar
                    </button>
                </form>
                <FormErrors errors={confirm.errors} />
            </div>
        );
    }

    const start: FormEventHandler = (e) => {
        e.preventDefault();
        enable.post('/settings/security/two-factor', { preserveScroll: true, onSuccess: () => enable.reset() });
    };

    return (
        <form onSubmit={start} className="space-y-3">
            <p className="text-sm text-slate-700">
                Además de tu contraseña, al entrar se te pedirá un código que cambia cada 30 segundos en tu celular. Aunque alguien descubra tu
                contraseña, no podrá entrar sin tu celular.
            </p>
            <FormErrors errors={enable.errors} />
            <Field id="enable-password" label="Tu contraseña (para confirmar)">
                <input
                    id="enable-password"
                    type="password"
                    autoComplete="current-password"
                    value={enable.data.password}
                    onChange={(e) => enable.setData('password', e.target.value)}
                    className={`${inputClass} sm:max-w-xs`}
                    required
                />
            </Field>
            <button type="submit" className={primaryButton} disabled={enable.processing}>
                Activar verificación en dos pasos
            </button>
        </form>
    );
}

function PasswordSection() {
    const form = useForm({ current_password: '', password: '', password_confirmation: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.put('/settings/password', { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="space-y-3">
            <FormErrors errors={form.errors} />
            <div className="grid gap-3 sm:grid-cols-3">
                <Field id="current_password" label="Contraseña actual">
                    <input
                        id="current_password"
                        type="password"
                        autoComplete="current-password"
                        value={form.data.current_password}
                        onChange={(e) => form.setData('current_password', e.target.value)}
                        className={inputClass}
                        required
                    />
                </Field>
                <Field id="password" label="Nueva contraseña">
                    <input
                        id="password"
                        type="password"
                        autoComplete="new-password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        className={inputClass}
                        required
                    />
                </Field>
                <Field id="password_confirmation" label="Repite la nueva contraseña">
                    <input
                        id="password_confirmation"
                        type="password"
                        autoComplete="new-password"
                        value={form.data.password_confirmation}
                        onChange={(e) => form.setData('password_confirmation', e.target.value)}
                        className={inputClass}
                        required
                    />
                </Field>
            </div>
            <button type="submit" className={primaryButton} disabled={form.processing}>
                Cambiar contraseña
            </button>
        </form>
    );
}

function timeAgo(iso: string): string {
    const minutes = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 60000));
    if (minutes < 2) return 'activa ahora';
    if (minutes < 60) return `hace ${minutes} min`;
    const hours = Math.round(minutes / 60);
    return hours === 1 ? 'hace 1 hora' : `hace ${hours} horas`;
}

function SessionsSection({ sessions }: { sessions: Session[] }) {
    const form = useForm({ password: '' });
    const others = sessions.filter((session) => !session.current).length;

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.delete('/settings/security/sessions', { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <div className="space-y-4">
            <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                {sessions.map((session) => (
                    <li key={session.key} className="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                        <div className="min-w-0">
                            <div className="font-medium text-slate-900">
                                {session.mobile ? '📱 ' : '💻 '}
                                {session.device}
                            </div>
                            <div className="text-xs text-slate-500">
                                {session.ip ?? 'IP desconocida'} · {timeAgo(session.last_active)}
                            </div>
                        </div>
                        {session.current && (
                            <span className="shrink-0 rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">
                                Este dispositivo
                            </span>
                        )}
                    </li>
                ))}
            </ul>
            {others > 0 ? (
                <form onSubmit={submit} className="space-y-3">
                    <p className="text-sm text-slate-600">
                        ¿No reconoces alguna, perdiste tu celular o entraste desde una computadora ajena? Cierra las demás sesiones: este dispositivo
                        sigue abierto.
                    </p>
                    <FormErrors errors={form.errors} />
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div className="sm:w-64">
                            <Field id="sessions-password" label="Tu contraseña (para confirmar)">
                                <input
                                    id="sessions-password"
                                    type="password"
                                    autoComplete="current-password"
                                    value={form.data.password}
                                    onChange={(e) => form.setData('password', e.target.value)}
                                    className={inputClass}
                                    required
                                />
                            </Field>
                        </div>
                        <button type="submit" className={secondaryButton} disabled={form.processing || form.data.password === ''}>
                            Cerrar las otras {others === 1 ? 'sesión' : `${others} sesiones`}
                        </button>
                    </div>
                </form>
            ) : (
                <p className="text-sm text-slate-600">Solo tienes abierta esta sesión.</p>
            )}
        </div>
    );
}

export default function Security({ twoFactor, required, recoveryCodes, sessions }: Props) {
    return (
        <AppLayout>
            <Head title="Mi cuenta" />
            <div className="mx-auto max-w-3xl space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Mi cuenta</h1>
                    <p className="text-sm text-slate-600">Tu contraseña, la verificación en dos pasos y los dispositivos donde entraste.</p>
                </div>

                {required && !twoFactor.enabled && (
                    <div className="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                        <span className="font-semibold">Obligatorio para el panel de plataforma.</span> Tu cuenta puede ver y suspender a todos los
                        comercios: actívala para entrar a Plataforma.
                    </div>
                )}

                {recoveryCodes && recoveryCodes.length > 0 && <RecoveryCodes codes={recoveryCodes} />}

                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Verificación en dos pasos</h2>
                    <TwoFactorSection twoFactor={twoFactor} />
                </section>

                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Contraseña</h2>
                    <PasswordSection />
                    <p className="text-xs text-slate-500">Al cambiarla se cierra tu sesión en los demás dispositivos.</p>
                </section>

                {sessions && (
                    <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                        <h2 className="text-sm font-semibold text-slate-900">Dispositivos con sesión abierta</h2>
                        <SessionsSection sessions={sessions} />
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
