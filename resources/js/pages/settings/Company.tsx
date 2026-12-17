import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { CompanySettings, UbigeoItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useMemo, useState } from 'react';

export default function CompanySettingsPage({
    company,
    ubigeos = [],
}: {
    company: CompanySettings;
    ubigeos?: UbigeoItem[];
}) {
    const [ubigeoSearch, setUbigeoSearch] = useState('');
    const [showUbigeoResults, setShowUbigeoResults] = useState(false);

    const { data, setData, post, processing, errors } = useForm<{
        ruc: string;
        razon_social: string;
        nombre_comercial: string;
        direccion: string;
        ubigeo: string;
        cta_detraccion: string;
        sunat_sol_user: string;
        sunat_sol_pass: string;
        sunat_env: 'beta' | 'prod';
        cdt_file: File | null;
        cdt_password: string;
        series_numbers: Record<string, string>;
    }>({
        ruc: company.ruc ?? '',
        razon_social: company.razon_social ?? '',
        nombre_comercial: company.nombre_comercial ?? '',
        direccion: company.direccion ?? '',
        ubigeo: company.ubigeo ?? '150101',
        cta_detraccion: company.cta_detraccion ?? '',
        sunat_sol_user: company.sunat_sol_user ?? '',
        sunat_sol_pass: '',
        sunat_env: company.sunat_env ?? 'beta',
        cdt_file: null,
        cdt_password: '',
        series_numbers: Object.fromEntries(company.series.map((s) => [String(s.id), String(s.current_number)])),
    });

    const resolvedUbigeo = useMemo(
        () => ubigeos.find((u) => u.code === data.ubigeo.trim()) ?? null,
        [ubigeos, data.ubigeo],
    );

    const filteredUbigeos = useMemo(() => {
        const q = ubigeoSearch.trim().toLowerCase();
        if (!q) return [];
        return ubigeos
            .filter(
                (u) =>
                    u.code.includes(q) ||
                    u.distrito.toLowerCase().includes(q) ||
                    u.provincia.toLowerCase().includes(q) ||
                    u.departamento.toLowerCase().includes(q),
            )
            .slice(0, 12);
    }, [ubigeos, ubigeoSearch]);

    useEffect(() => {
        setData('series_numbers', Object.fromEntries(company.series.map((s) => [String(s.id), String(s.current_number)])));
    }, [company.series, setData]);

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        post('/settings/company', { forceFormData: true });
    };

    return (
        <AppLayout>
            <Head title="Empresa / CDT" />
            <div className="mx-auto max-w-3xl space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Configuración de Empresa & Certificado CDT</h1>
                    <p className="text-sm text-slate-600">Credenciales SUNAT SOL, entorno Beta/Producción y certificado digital (.pfx / .pem)</p>
                </div>

                <form onSubmit={handleSubmit} className="space-y-4 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <FormErrors errors={errors} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">RUC (11 dígitos)</label>
                            <input
                                type="text"
                                value={data.ruc}
                                onChange={(e) => setData('ruc', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                            {errors.ruc && <p className="text-xs text-red-600">{errors.ruc}</p>}
                        </div>
                        <div className="relative">
                            <label className="mb-1 block text-xs font-medium text-slate-700">Ubigeo INEI (6 dígitos)</label>
                            <input
                                type="text"
                                value={data.ubigeo}
                                onChange={(e) => setData('ubigeo', e.target.value)}
                                placeholder="050101"
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                            {resolvedUbigeo ? (
                                <p className="mt-1 text-xs font-medium text-emerald-700">
                                    {resolvedUbigeo.distrito} · {resolvedUbigeo.provincia} · {resolvedUbigeo.departamento}
                                </p>
                            ) : company.departamento && company.ubigeo === data.ubigeo ? (
                                <p className="mt-1 text-xs font-medium text-emerald-700">
                                    {company.distrito} · {company.provincia} · {company.departamento}
                                </p>
                            ) : (
                                <p className="mt-1 text-xs text-amber-700">Ubigeo no reconocido en catálogo INEI</p>
                            )}
                            {errors.ubigeo && <p className="text-xs text-red-600">{errors.ubigeo}</p>}

                            {ubigeos.length > 0 && (
                                <div className="mt-2">
                                    <input
                                        type="search"
                                        value={ubigeoSearch}
                                        onFocus={() => setShowUbigeoResults(true)}
                                        onChange={(e) => {
                                            setUbigeoSearch(e.target.value);
                                            setShowUbigeoResults(true);
                                        }}
                                        placeholder="Buscar distrito (ej. Ayacucho, Huamanga)..."
                                        className="w-full rounded-md border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs"
                                    />
                                    {showUbigeoResults && filteredUbigeos.length > 0 && (
                                        <ul className="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
                                            {filteredUbigeos.map((u) => (
                                                <li key={u.code}>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setData('ubigeo', u.code);
                                                            setUbigeoSearch(`${u.distrito}, ${u.provincia}`);
                                                            setShowUbigeoResults(false);
                                                        }}
                                                        className="flex w-full items-center justify-between px-3 py-1.5 text-left text-xs hover:bg-slate-100"
                                                    >
                                                        <span>
                                                            <strong>{u.distrito}</strong> · {u.provincia} ({u.departamento})
                                                        </span>
                                                        <span className="font-mono text-slate-500">{u.code}</span>
                                                    </button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </div>
                        <div className="sm:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700">Razón Social</label>
                            <input
                                type="text"
                                value={data.razon_social}
                                onChange={(e) => setData('razon_social', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Nombre Comercial</label>
                            <input
                                type="text"
                                value={data.nombre_comercial}
                                onChange={(e) => setData('nombre_comercial', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Cuenta Detracción Banco de la Nación</label>
                            <input
                                type="text"
                                value={data.cta_detraccion}
                                onChange={(e) => setData('cta_detraccion', e.target.value)}
                                placeholder="00-000-123456"
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>
                        <div className="sm:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700">Dirección Fiscal</label>
                            <input
                                type="text"
                                value={data.direccion}
                                onChange={(e) => setData('direccion', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                    </div>

                    <div className="grid gap-3 border-t border-slate-200 pt-4 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Usuario SOL</label>
                            <input
                                type="text"
                                value={data.sunat_sol_user}
                                onChange={(e) => setData('sunat_sol_user', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">
                                {company.has_sol_pass ? 'Clave SOL (dejar vacío para mantener)' : 'Clave SOL *'}
                            </label>
                            <input
                                type="password"
                                value={data.sunat_sol_pass}
                                onChange={(e) => setData('sunat_sol_pass', e.target.value)}
                                className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                required={!company.has_sol_pass}
                            />
                            {errors.sunat_sol_pass && <p className="text-xs text-red-600">{errors.sunat_sol_pass}</p>}
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Entorno SUNAT</label>
                            <select
                                value={data.sunat_env}
                                onChange={(e) => setData('sunat_env', e.target.value as 'beta' | 'prod')}
                                className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"
                            >
                                <option value="beta">FE_BETA (Homologación)</option>
                                <option value="prod">FE_PRODUCCION</option>
                            </select>
                            {data.sunat_env !== (company.sunat_env ?? 'beta') && (
                                <p className="mt-1 text-xs text-amber-700">
                                    {data.sunat_env === 'prod'
                                        ? 'Al guardar, la numeración de producción empieza en 1. Los comprobantes de prueba se conservan marcados como "Prueba".'
                                        : 'Al guardar, lo que emitas será de prueba (sin valor tributario) y seguirá la numeración de beta.'}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="space-y-3 border-t border-slate-200 pt-4">
                        <div className="flex items-center justify-between text-xs">
                            <span className="font-semibold text-slate-800">Certificado Digital Tributario (CDT)</span>
                            <span
                                className={`rounded-full px-2.5 py-0.5 font-medium ${
                                    company.has_cdt ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'
                                }`}
                            >
                                {company.has_cdt ? 'CDT Instalado' : 'Pendiente de instalar'}
                            </span>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Archivo .PFX / .P12 / .PEM</label>
                                <input
                                    type="file"
                                    accept=".pfx,.p12,.pem"
                                    onChange={(e) => setData('cdt_file', e.target.files?.[0] ?? null)}
                                    className="w-full text-xs text-slate-600"
                                />
                                {errors.cdt_file && <p className="text-xs text-red-600">{errors.cdt_file}</p>}
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Contraseña del .PFX</label>
                                <input
                                    type="password"
                                    value={data.cdt_password}
                                    onChange={(e) => setData('cdt_password', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                />
                                {errors.cdt_password && <p className="text-xs text-red-600">{errors.cdt_password}</p>}
                            </div>
                        </div>
                    </div>

                    <div className="space-y-2 border-t border-slate-200 pt-4">
                        <div className="flex items-center justify-between">
                            <h2 className="text-sm font-semibold text-slate-900">Series activas</h2>
                            {company.series.some((s) => s.can_edit_correlative) && (
                                <span className="text-xs text-slate-500">
                                    Puedes fijar el correlativo inicial mientras la serie no tenga CPE emitidos
                                </span>
                            )}
                        </div>
                        {company.series.length === 0 ? (
                            <p className="text-xs text-slate-500">
                                Se sembrarán F001, B001, FC01, BC01 y el cliente genérico CLIENTES VARIOS al guardar.
                            </p>
                        ) : (
                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                {company.series.map((s) => (
                                    <div key={s.id} className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                        <div className="font-bold text-slate-900">{s.prefix}</div>
                                        <div className="mb-2 text-slate-600">
                                            Tipo {s.doc_type} · Actual: {s.current_number}
                                        </div>
                                        {s.can_edit_correlative ? (
                                            <div>
                                                <label className="mb-1 block text-[11px] font-medium text-slate-600">
                                                    Último correlativo emitido
                                                </label>
                                                <input
                                                    type="number"
                                                    min={0}
                                                    max={99999999}
                                                    value={data.series_numbers[String(s.id)] ?? String(s.current_number)}
                                                    onChange={(e) =>
                                                        setData('series_numbers', {
                                                            ...data.series_numbers,
                                                            [String(s.id)]: e.target.value,
                                                        })
                                                    }
                                                    className="w-full rounded border border-slate-300 bg-white px-2 py-1 text-xs"
                                                />
                                            </div>
                                        ) : (
                                            <div className="text-[11px] text-slate-500">Bloqueada (ya tiene CPE)</div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="flex justify-end pt-2">
                        <button
                            type="submit"
                            disabled={processing}
                            className="rounded-lg bg-slate-900 px-5 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                        >
                            {processing ? 'Guardando...' : 'Guardar Configuración'}
                        </button>
                    </div>
                </form>
            </div>
        </AppLayout>
    );
}
