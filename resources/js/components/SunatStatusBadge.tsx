/** Pass env so documents issued in SUNAT beta are never mistaken for real ones. */
export function SunatStatusBadge({ status, env }: { status: string; env?: string }) {
    const map: Record<string, { label: string; cls: string }> = {
        accepted: { label: 'Aceptado SUNAT', cls: 'bg-emerald-100 text-emerald-800' },
        accepted_with_obs: { label: 'Aceptado (Obs.)', cls: 'bg-emerald-100 text-emerald-800' },
        pending_send: { label: 'Emitido (en cola SUNAT)', cls: 'bg-amber-100 text-amber-800' },
        sending: { label: 'Enviando a SUNAT', cls: 'bg-amber-100 text-amber-800' },
        pending_cdr_recovery: { label: 'Recuperando CDR', cls: 'bg-amber-100 text-amber-800' },
        recovering_cdr: { label: 'Recuperando CDR', cls: 'bg-amber-100 text-amber-800' },
        rejected: { label: 'Requiere corrección', cls: 'bg-red-100 text-red-800' },
        failed_permanent: { label: 'Plazo vencido', cls: 'bg-red-100 text-red-800' },
    };
    const cfg = map[status] ?? { label: status, cls: 'bg-slate-100 text-slate-800' };

    const badge = <span className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${cfg.cls}`}>{cfg.label}</span>;
    if (env !== 'beta') {
        return badge;
    }

    return (
        <span className="inline-flex flex-wrap items-center gap-1">
            <span
                className="inline-flex rounded-full border border-red-300 px-2 py-0.5 text-xs font-semibold text-red-700"
                title="Emitido en SUNAT beta: sin valor tributario"
            >
                Prueba
            </span>
            {badge}
        </span>
    );
}
