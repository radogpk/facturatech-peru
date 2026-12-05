import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type ApiTokenRow = {
    id: number;
    name: string;
    token_prefix: string;
    last_used_at: string | null;
    revoked_at: string | null;
    created_at: string;
};

type Props = {
    tokens: ApiTokenRow[];
    webhook: { url: string | null; has_secret: boolean };
    apiBaseUrl: string;
    newToken?: string | null;
    newWebhookSecret?: string | null;
};

const formatDate = (value: string | null) => (value ? new Date(value).toLocaleString('es-PE') : '—');

function SecretOnce({ label, value }: { label: string; value: string }) {
    const [copied, setCopied] = useState(false);

    return (
        <div className="space-y-2 rounded-xl border border-amber-300 bg-amber-50 p-4">
            <p className="text-sm font-semibold text-amber-950">{label}</p>
            <p className="text-xs text-amber-900">Guárdalo ahora en la configuración de tu app. Por seguridad no se volverá a mostrar.</p>
            <div className="flex flex-col gap-2 sm:flex-row">
                <code className="flex-1 overflow-x-auto rounded-md bg-white px-3 py-2 font-mono text-xs break-all text-slate-900 ring-1 ring-amber-200">
                    {value}
                </code>
                <button
                    type="button"
                    onClick={() => navigator.clipboard?.writeText(value).then(() => setCopied(true))}
                    className="rounded-md bg-amber-600 px-3 py-2 text-xs font-semibold text-white hover:bg-amber-700"
                >
                    {copied ? 'Copiado' : 'Copiar'}
                </button>
            </div>
        </div>
    );
}

export default function IntegrationsSettings({ tokens, webhook, apiBaseUrl, newToken, newWebhookSecret }: Props) {
    const tokenForm = useForm({ name: '' });
    const webhookForm = useForm<{ url: string; rotate_secret: boolean }>({ url: webhook.url ?? '', rotate_secret: false });

    const createToken = (e: FormEvent) => {
        e.preventDefault();
        tokenForm.post('/settings/integrations/tokens', { onSuccess: () => tokenForm.reset() });
    };

    const saveWebhook = (e: FormEvent) => {
        e.preventDefault();
        webhookForm.transform((data) => ({ ...data, url: data.url.trim() === '' ? null : data.url.trim() }));
        webhookForm.post('/settings/integrations/webhook', { preserveScroll: true });
    };

    const revoke = (token: ApiTokenRow) => {
        if (window.confirm(`¿Revocar el token "${token.name}"? Las apps que lo usen dejarán de emitir comprobantes.`)) {
            router.delete(`/settings/integrations/tokens/${token.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout>
            <Head title="Integraciones / API" />
            <div className="mx-auto max-w-3xl space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Integraciones / API</h1>
                    <p className="text-sm text-slate-600">
                        Conecta tu app de delivery o tu sistema de ventas para que los comprobantes se emitan solos al cerrar cada pedido.
                    </p>
                </div>

                {newToken && <SecretOnce label="Nuevo token de API" value={newToken} />}
                {newWebhookSecret && <SecretOnce label="Secreto para verificar el webhook" value={newWebhookSecret} />}

                <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <div>
                        <h2 className="text-sm font-semibold text-slate-900">Tokens de API</h2>
                        <p className="text-xs text-slate-500">
                            Envía el token en la cabecera <code className="font-mono">Authorization: Bearer …</code> a{' '}
                            <code className="font-mono break-all">{apiBaseUrl}</code>. Crea un token por app para poder revocarlos por separado.
                        </p>
                    </div>

                    <form onSubmit={createToken} className="flex flex-col gap-2 sm:flex-row sm:items-end">
                        <div className="flex-1">
                            <label className="mb-1 block text-xs font-medium text-slate-700">Nombre del token</label>
                            <input
                                type="text"
                                value={tokenForm.data.name}
                                onChange={(e) => tokenForm.setData('name', e.target.value)}
                                placeholder="App delivery - producción"
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                            {tokenForm.errors.name && <p className="text-xs text-red-600">{tokenForm.errors.name}</p>}
                        </div>
                        <button
                            type="submit"
                            disabled={tokenForm.processing}
                            className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                        >
                            Crear token
                        </button>
                    </form>

                    {tokens.length === 0 ? (
                        <p className="rounded-md bg-slate-50 px-3 py-4 text-center text-xs text-slate-500">
                            Aún no hay tokens. Crea uno para conectar tu primera app.
                        </p>
                    ) : (
                        <ul className="divide-y divide-slate-100 rounded-md border border-slate-200">
                            {tokens.map((token) => (
                                <li key={token.id} className="flex flex-col gap-2 px-3 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <div className="font-medium text-slate-900">
                                            {token.name} <code className="ml-1 font-mono text-xs text-slate-500">{token.token_prefix}…</code>
                                        </div>
                                        <div className="text-xs text-slate-500">
                                            Creado {formatDate(token.created_at)} · Último uso {formatDate(token.last_used_at)}
                                        </div>
                                    </div>
                                    {token.revoked_at ? (
                                        <span className="text-xs font-medium text-slate-500">Revocado {formatDate(token.revoked_at)}</span>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => revoke(token)}
                                            className="self-start rounded-md border border-red-300 px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 sm:self-auto"
                                        >
                                            Revocar
                                        </button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <div>
                        <h2 className="text-sm font-semibold text-slate-900">Webhook de estado SUNAT</h2>
                        <p className="text-xs text-slate-500">
                            Avisamos a tu app cuando SUNAT acepta, rechaza o no pudo recibir un comprobante. Cada aviso va firmado con el secreto en
                            la cabecera <code className="font-mono">X-FacturaTech-Signature</code>.
                        </p>
                    </div>

                    <form onSubmit={saveWebhook} className="space-y-3">
                        <FormErrors errors={webhookForm.errors} />
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">URL HTTPS (vacío para desactivar)</label>
                            <input
                                type="url"
                                value={webhookForm.data.url}
                                onChange={(e) => webhookForm.setData('url', e.target.value)}
                                placeholder="https://api.tu-delivery.pe/webhooks/facturacion"
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        {webhook.has_secret && (
                            <label className="flex items-center gap-2 text-xs text-slate-700">
                                <input
                                    type="checkbox"
                                    checked={webhookForm.data.rotate_secret}
                                    onChange={(e) => webhookForm.setData('rotate_secret', e.target.checked)}
                                />
                                Generar un secreto nuevo (el anterior deja de ser válido)
                            </label>
                        )}
                        <div className="flex justify-end">
                            <button
                                type="submit"
                                disabled={webhookForm.processing}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                Guardar webhook
                            </button>
                        </div>
                    </form>
                </section>
            </div>
        </AppLayout>
    );
}
