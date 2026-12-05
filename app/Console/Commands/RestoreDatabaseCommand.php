<?php

namespace App\Console\Commands;

use App\Support\DatabaseBackup;
use Illuminate\Console\Command;
use Throwable;

class RestoreDatabaseCommand extends Command
{
    protected $signature = 'backup:restore {path? : Ruta del respaldo (por defecto, el más reciente)} {--list : Solo listar los respaldos disponibles}';

    protected $description = 'Restaura un respaldo sobre una base de datos recién migrada y vacía.';

    public function handle(): int
    {
        $backups = DatabaseBackup::list();

        if ($this->option('list')) {
            if ($backups === []) {
                $this->warn('No hay respaldos.');
            }
            foreach ($backups as $path) {
                $this->line($path);
            }

            return self::SUCCESS;
        }

        $path = $this->argument('path') ?? ($backups[0] ?? null);
        if ($path === null) {
            $this->error('No hay respaldos para restaurar.');

            return self::FAILURE;
        }

        if (! $this->option('no-interaction') && ! $this->confirm("¿Restaurar {$path}? Solo funciona sobre una base vacía (php artisan migrate:fresh).")) {
            return self::FAILURE;
        }

        try {
            $result = DatabaseBackup::restore($path);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Restaurado el respaldo del {$result['created_at']}: ".number_format($result['rows']).' filas.');

        return self::SUCCESS;
    }
}
