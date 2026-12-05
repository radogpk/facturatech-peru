import { FormErrors } from '@/components/FormErrors';
import AppLayout from '@/layouts/AppLayout';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

type Member = { id: number; name: string; email: string; role: 'admin' | 'cashier'; created_at: string; is_me: boolean };

type Props = { members: Member[]; inviteLink?: { email: string; url: string } | null };

const ROLE_LABEL: Record<Member['role'], string> = { admin: 'Administrador', cashier: 'Cajero' };

export default function TeamSettings({ members, inviteLink }: Props) {
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [copied, setCopied] = useState(false);
    const form = useForm<{ name: string; email: string; role: Member['role'] }>({ name: '', email: '', role: 'cashier' });

    const invite = (e: FormEvent) => {
        e.preventDefault();
        form.post('/settings/team', { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const changeRole = (member: Member, role: Member['role']) => {
        router.patch(`/settings/team/${member.id}`, { role }, { preserveScroll: true });
    };

    const remove = (member: Member) => {
        if (window.confirm(`¿Quitar el acceso de ${member.name} (${member.email})? Ya no podrá entrar ni emitir comprobantes.`)) {
            router.delete(`/settings/team/${member.id}`, { preserveScroll: true });
        }
    };

    const whatsappText = inviteLink ? encodeURIComponent(`Te invité a facturar en nuestra empresa. Crea tu contraseña aquí: ${inviteLink.url}`) : '';

    return (
        <AppLayout>
            <Head title="Equipo" />
            <div className="mx-auto max-w-3xl space-y-6">
                <div>
                    <h1 className="text-xl font-bold text-slate-900">Equipo</h1>
                    <p className="text-sm text-slate-600">
                        Invita a tus cajeros para que emitan comprobantes. Los administradores además configuran la empresa, el equipo y las
                        integraciones.
                    </p>
                </div>

                {inviteLink && (
                    <div className="space-y-2 rounded-xl border border-emerald-300 bg-emerald-50 p-4">
                        <p className="text-sm font-semibold text-emerald-950">Enlace de invitación para {inviteLink.email}</p>
                        <p className="text-xs text-emerald-900">
                            Lo enviamos por correo. Si no le llega, compártelo tú: sirve para crear su contraseña y vence en 60 minutos. Si vence,
                            puede pedir uno nuevo con "¿Olvidaste tu contraseña?" en el inicio de sesión.
                        </p>
                        <code className="block overflow-x-auto rounded-md bg-white px-3 py-2 font-mono text-xs break-all text-slate-900 ring-1 ring-emerald-200">
                            {inviteLink.url}
                        </code>
                        <div className="flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={() => navigator.clipboard?.writeText(inviteLink.url).then(() => setCopied(true))}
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
                )}

                {errors.member && <div className="rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">{errors.member}</div>}

                <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-5 shadow-xs">
                    <h2 className="text-sm font-semibold text-slate-900">Invitar a una persona</h2>
                    <form onSubmit={invite} className="space-y-3">
                        <FormErrors errors={form.errors} />
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Nombre</label>
                                <input
                                    type="text"
                                    value={form.data.name}
                                    onChange={(e) => form.setData('name', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                    required
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Correo</label>
                                <input
                                    type="email"
                                    value={form.data.email}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                    className="w-full rounded-md border border-slate-300 px-3 py-2 text-sm"
                                    required
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Rol</label>
                                <select
                                    value={form.data.role}
                                    onChange={(e) => form.setData('role', e.target.value as Member['role'])}
                                    className="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm"
                                >
                                    <option value="cashier">Cajero</option>
                                    <option value="admin">Administrador</option>
                                </select>
                            </div>
                        </div>
                        <div className="flex justify-end">
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
                            >
                                Invitar
                            </button>
                        </div>
                    </form>
                </section>

                <section className="rounded-xl border border-slate-200 bg-white shadow-xs">
                    <div className="border-b border-slate-200 px-4 py-3">
                        <h2 className="text-sm font-semibold text-slate-900">Personas con acceso ({members.length})</h2>
                    </div>
                    <ul className="divide-y divide-slate-100">
                        {members.map((member) => (
                            <li key={member.id} className="flex flex-col gap-2 px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                                <div className="min-w-0">
                                    <div className="font-medium text-slate-900">
                                        {member.name} {member.is_me && <span className="text-xs font-normal text-slate-500">(tú)</span>}
                                    </div>
                                    <div className="truncate text-xs text-slate-500">{member.email}</div>
                                </div>
                                <div className="flex items-center gap-2">
                                    <select
                                        value={member.role}
                                        onChange={(e) => changeRole(member, e.target.value as Member['role'])}
                                        aria-label={`Rol de ${member.name}`}
                                        className="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs"
                                    >
                                        <option value="admin">{ROLE_LABEL.admin}</option>
                                        <option value="cashier">{ROLE_LABEL.cashier}</option>
                                    </select>
                                    {!member.is_me && (
                                        <button
                                            type="button"
                                            onClick={() => remove(member)}
                                            className="rounded-md border border-red-300 px-2.5 py-1 text-xs font-semibold text-red-700 hover:bg-red-50"
                                        >
                                            Quitar
                                        </button>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
            </div>
        </AppLayout>
    );
}
