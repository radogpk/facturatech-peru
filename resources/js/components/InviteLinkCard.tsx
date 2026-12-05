import { useState } from 'react';

type Props = {
    email: string;
    url: string;
    /** Text sent by WhatsApp before the link. */
    whatsappMessage: string;
};

/** Shows a freshly created password link once, so it can be shared if the email does not arrive. */
export function InviteLinkCard({ email, url, whatsappMessage }: Props) {
    const [copied, setCopied] = useState(false);
    const whatsappText = encodeURIComponent(`${whatsappMessage} ${url}`);

    return (
        <div className="space-y-2 rounded-xl border border-emerald-300 bg-emerald-50 p-4">
            <p className="text-sm font-semibold text-emerald-950">Enlace de invitación para {email}</p>
            <p className="text-xs text-emerald-900">
                Lo enviamos por correo. Si no le llega, compártelo tú: sirve para crear su contraseña y vence en 60 minutos. Si vence, puede pedir uno
                nuevo con "¿Olvidaste tu contraseña?" en el inicio de sesión.
            </p>
            <code className="block overflow-x-auto rounded-md bg-white px-3 py-2 font-mono text-xs break-all text-slate-900 ring-1 ring-emerald-200">
                {url}
            </code>
            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    onClick={() => navigator.clipboard?.writeText(url).then(() => setCopied(true))}
                    className="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700"
                >
                    {copied ? 'Copiado' : 'Copiar enlace'}
                </button>
                <a
                    href={`https://wa.me/?text=${whatsappText}`}
                    target="_blank"
                    rel="noreferrer"
                    className="rounded-md border border-emerald-400 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100"
                >
                    Enviar por WhatsApp
                </a>
            </div>
        </div>
    );
}
