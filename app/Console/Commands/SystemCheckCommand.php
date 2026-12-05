<?php

namespace App\Console\Commands;

use App\Support\SystemHealth;
use Illuminate\Console\Command;

class SystemCheckCommand extends Command
{
    protected $signature = 'system:check';

    protected $description = 'Verifica base de datos, almacenamiento, cola, tareas programadas, respaldos, correo y configuración.';

    public function handle(): int
    {
        $checks = SystemHealth::checks();
        $icons = ['ok' => '<fg=green>OK</>', 'warn' => '<fg=yellow>AVISO</>', 'fail' => '<fg=red>FALLA</>'];

        $this->table(['Estado', 'Componente', 'Detalle'], array_map(
            fn (array $check) => [$icons[$check['status']], $check['label'], $check['detail']],
            $checks,
        ));

        return collect($checks)->contains('status', 'fail') ? self::FAILURE : self::SUCCESS;
    }
}
