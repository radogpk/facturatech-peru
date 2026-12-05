<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Console\Command;

/** For someone who lost both the phone and the recovery codes: run from the server shell (Render → Shell). */
class ResetTwoFactorCommand extends Command
{
    protected $signature = 'users:reset-2fa {email : Correo del usuario}';

    protected $description = 'Desactiva la verificación en dos pasos de un usuario que perdió su celular y sus códigos de respaldo.';

    public function handle(): int
    {
        $user = User::where('email', mb_strtolower((string) $this->argument('email')))->first();
        if (! $user) {
            $this->error('No existe un usuario con ese correo.');

            return self::FAILURE;
        }

        TwoFactor::disable($user);
        AuditLog::record('auth.two_factor_disabled', 'Verificación en dos pasos desactivada desde el servidor (usuario sin acceso a su celular)', $user, [], $user->company_id, $user);
        $this->info("Listo: {$user->email} entra solo con su contraseña. Pídele que vuelva a activar la verificación en Mi cuenta.");

        return self::SUCCESS;
    }
}
