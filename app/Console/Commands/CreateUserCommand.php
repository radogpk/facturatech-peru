<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class CreateUserCommand extends Command
{
    protected $signature = 'users:create
        {email : Correo del usuario}
        {--name= : Nombre visible (por defecto, la parte del correo antes de @)}
        {--ruc= : RUC de una empresa existente a la que se une el usuario}
        {--role=admin : admin o cashier}';

    protected $description = 'Da de alta un usuario (registro público cerrado) e imprime su enlace para definir contraseña.';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $role = (string) $this->option('role');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Correo inválido.');

            return self::FAILURE;
        }

        if (! in_array($role, ['admin', 'cashier'], true)) {
            $this->error('El rol debe ser admin o cashier.');

            return self::FAILURE;
        }

        if (User::where('email', $email)->exists()) {
            $this->error("Ya existe un usuario con el correo {$email}.");

            return self::FAILURE;
        }

        $companyId = null;
        if ($ruc = $this->option('ruc')) {
            $company = Company::where('ruc', $ruc)->first();
            if ($company === null) {
                $this->error("No existe una empresa con RUC {$ruc}.");

                return self::FAILURE;
            }
            $companyId = $company->id;
        }

        $user = User::create([
            'name' => $this->option('name') ?: Str::before($email, '@'),
            'email' => $email,
            'password' => Str::password(32),
            'company_id' => $companyId,
            'role' => $role,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $token = Password::broker()->createToken($user);
        $link = route('password.reset', ['token' => $token, 'email' => $email]);

        $this->info("Usuario creado: {$email}".($companyId ? " (empresa RUC {$this->option('ruc')}, rol {$role})" : ' (configurará su empresa al ingresar)'));
        $this->line('Envíale este enlace para que defina su contraseña (vence según auth.passwords.users.expire):');
        $this->line($link);

        return self::SUCCESS;
    }
}
