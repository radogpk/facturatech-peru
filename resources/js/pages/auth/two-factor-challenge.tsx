import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';

export default function TwoFactorChallenge() {
    const [useRecovery, setUseRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ code: '', recovery_code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post('/two-factor-challenge', { onFinish: () => reset() });
    };

    const toggle = () => {
        setUseRecovery(!useRecovery);
        clearErrors();
        reset();
    };

    return (
        <AuthLayout
            title="Verificación en dos pasos"
            description={
                useRecovery
                    ? 'Escribe uno de los códigos de respaldo que guardaste al activar la verificación.'
                    : 'Abre tu app de autenticación (Google Authenticator, Microsoft Authenticator...) y escribe el código de 6 dígitos.'
            }
        >
            <Head title="Verificación en dos pasos" />

            <form className="flex flex-col gap-6" onSubmit={submit}>
                {useRecovery ? (
                    <div className="grid gap-2">
                        <Label htmlFor="recovery_code">Código de respaldo</Label>
                        <Input
                            id="recovery_code"
                            autoFocus
                            autoComplete="off"
                            value={data.recovery_code}
                            onChange={(e) => setData('recovery_code', e.target.value)}
                            placeholder="XXXXX-XXXXX"
                        />
                        <InputError message={errors.recovery_code} />
                    </div>
                ) : (
                    <div className="grid gap-2">
                        <Label htmlFor="code">Código de 6 dígitos</Label>
                        <Input
                            id="code"
                            autoFocus
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={7}
                            value={data.code}
                            onChange={(e) => setData('code', e.target.value)}
                            placeholder="123456"
                            className="text-center text-lg tracking-[0.4em]"
                        />
                        <InputError message={errors.code} />
                    </div>
                )}

                <Button type="submit" className="w-full" disabled={processing}>
                    {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                    Verificar y entrar
                </Button>

                <div className="text-muted-foreground flex flex-col items-center gap-2 text-center text-sm">
                    <button type="button" onClick={toggle} className="underline underline-offset-4 hover:text-slate-900">
                        {useRecovery ? 'Usar el código de la app' : '¿Perdiste tu celular? Usa un código de respaldo'}
                    </button>
                    <TextLink href={route('login')}>Volver a ingresar la contraseña</TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
