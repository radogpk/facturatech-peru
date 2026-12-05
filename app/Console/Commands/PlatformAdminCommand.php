<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class PlatformAdminCommand extends Command
{
    protected $signature = 'users:platform-admin {email : Correo de un usuario existente} {--revoke : Quitar el acceso}';

    protected $description = 'Da (o quita) acceso al panel de plataforma, donde se ven y suspenden todos los comercios.';

    public function handle(): int
    {
        $user = User::where('email', Str::lower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->error('No existe un usuario con ese correo. Créalo primero con users:create.');

            return self::FAILURE;
        }

        $grant = ! $this->option('revoke');
        $user->forceFill(['is_platform_admin' => $grant])->save();

        $this->info($grant
            ? "{$user->email} ahora puede entrar a /platform."
            : "{$user->email} ya no tiene acceso a /platform.");

        return self::SUCCESS;
    }
}
