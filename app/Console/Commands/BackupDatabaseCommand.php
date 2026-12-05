<?php

namespace App\Console\Commands;

use App\Support\DatabaseBackup;
use Illuminate\Console\Command;
use Throwable;

class BackupDatabaseCommand extends Command
{
    protected $signature = 'backup:run {--keep-days=30 : Borra respaldos más antiguos que estos días (siempre conserva los 7 últimos)}';

    protected $description = 'Respaldo cifrado de la base de datos en el almacenamiento de comprobantes (programado a diario).';

    public function handle(): int
    {
        try {
            $backup = DatabaseBackup::create();
        } catch (Throwable $e) {
            report($e);
            $this->error('No se pudo crear el respaldo: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Respaldo creado: %s (%s filas, %s KB).', $backup['path'], number_format($backup['rows']), number_format($backup['bytes'] / 1024, 1)));

        foreach (DatabaseBackup::prune((int) $this->option('keep-days')) as $deleted) {
            $this->line("Eliminado por antigüedad: {$deleted}");
        }

        return self::SUCCESS;
    }
}
