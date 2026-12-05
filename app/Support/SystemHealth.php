<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers "is everything that sends documents to SUNAT actually running?". On free hosting the queue
 * worker and scheduler stop silently when the server sleeps, so this is checked, not assumed.
 */
final class SystemHealth
{
    public const SCHEDULER_HEARTBEAT_KEY = 'system:scheduler-heartbeat';

    /** @return list<array{key: string, label: string, status: 'ok'|'warn'|'fail', detail: string}> */
    public static function checks(): array
    {
        return [
            self::database(),
            self::storage(),
            self::scheduler(),
            self::queue(),
            self::backup(),
            self::mail(),
            self::configuration(),
        ];
    }

    public static function heartbeat(): void
    {
        Cache::forever(self::SCHEDULER_HEARTBEAT_KEY, now()->toIso8601String());
    }

    private static function database(): array
    {
        try {
            DB::select('select 1');

            return self::result('database', 'Base de datos', 'ok', 'Conectada.');
        } catch (Throwable $e) {
            return self::result('database', 'Base de datos', 'fail', 'Sin conexión: '.Str::limit($e->getMessage(), 120));
        }
    }

    private static function storage(): array
    {
        $disk = CpeStorage::disk();
        $probe = 'health/probe-'.Str::random(8).'.txt';

        try {
            $disk->put($probe, 'ok');
            $readable = $disk->get($probe) === 'ok';
            $disk->delete($probe);

            return $readable
                ? self::result('storage', 'Almacenamiento de XML y CDR', 'ok', 'Lectura y escritura correctas en el disco "'.CpeStorage::diskName().'".')
                : self::result('storage', 'Almacenamiento de XML y CDR', 'fail', 'Se escribió el archivo de prueba pero no se pudo leer.');
        } catch (Throwable $e) {
            return self::result('storage', 'Almacenamiento de XML y CDR', 'fail', 'No se puede escribir: '.Str::limit($e->getMessage(), 120));
        }
    }

    private static function scheduler(): array
    {
        $last = Cache::get(self::SCHEDULER_HEARTBEAT_KEY);
        if ($last === null) {
            return self::result('scheduler', 'Tareas programadas', 'fail', 'Nunca se ejecutaron: los reintentos, alertas y respaldos no corren. Revisa "schedule:work".');
        }

        $minutes = (int) CarbonImmutable::parse($last)->diffInMinutes(now());

        return $minutes <= 5
            ? self::result('scheduler', 'Tareas programadas', 'ok', 'Activas (última señal hace '.($minutes === 0 ? 'menos de un minuto' : "{$minutes} min").').')
            : self::result('scheduler', 'Tareas programadas', 'fail', "Detenidas desde hace {$minutes} min: el servidor puede estar dormido o el proceso caído.");
    }

    private static function queue(): array
    {
        $driver = (string) config('queue.default');
        if ($driver === 'sync') {
            return self::result('queue', 'Cola de envío a SUNAT', 'warn', 'Modo síncrono: cada emisión espera la respuesta de SUNAT.');
        }
        if ($driver !== 'database') {
            return self::result('queue', 'Cola de envío a SUNAT', 'ok', "Cola \"{$driver}\" (sin verificación automática).");
        }

        $pending = DB::table('jobs')->whereNull('reserved_at')->count();
        $oldest = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDays(7))->count();
        $waitMinutes = $oldest ? intdiv(max(0, now()->timestamp - (int) $oldest), 60) : 0;

        if ($waitMinutes > 10) {
            return self::result('queue', 'Cola de envío a SUNAT', 'fail', "{$pending} trabajos esperando hace {$waitMinutes} min: el procesador de la cola no está corriendo.");
        }
        if ($failed > 0) {
            return self::result('queue', 'Cola de envío a SUNAT', 'warn', "{$failed} trabajos fallidos en los últimos 7 días (revisa los registros).");
        }

        return self::result('queue', 'Cola de envío a SUNAT', 'ok', $pending === 0 ? 'Al día, sin pendientes.' : "{$pending} en proceso.");
    }

    private static function backup(): array
    {
        $last = Cache::get(DatabaseBackup::LAST_BACKUP_CACHE_KEY);
        if ($last === null) {
            return self::result('backup', 'Respaldo diario', 'warn', 'Aún no hay respaldos. Se crean a las 03:15 o con "php artisan backup:run".');
        }

        $hours = (int) CarbonImmutable::parse($last['at'])->diffInHours(now());
        $detail = "Último hace {$hours} h ({$last['rows']} filas, ".number_format($last['bytes'] / 1024, 1).' KB).';

        return match (true) {
            $hours <= 26 => self::result('backup', 'Respaldo diario', 'ok', $detail),
            $hours <= 50 => self::result('backup', 'Respaldo diario', 'warn', $detail.' Se saltó el último.'),
            default => self::result('backup', 'Respaldo diario', 'fail', $detail.' Los respaldos se detuvieron.'),
        };
    }

    private static function mail(): array
    {
        $mailer = (string) config('mail.default');

        return in_array($mailer, ['log', 'array'], true)
            ? self::result('mail', 'Correo', 'warn', "Sin SMTP (\"{$mailer}\"): no llegan invitaciones, alertas ni comprobantes a los clientes.")
            : self::result('mail', 'Correo', 'ok', "Enviando por \"{$mailer}\" desde ".config('mail.from.address').'.');
    }

    private static function configuration(): array
    {
        $problems = [];
        if (app()->isProduction()) {
            if (config('app.debug')) {
                $problems[] = 'APP_DEBUG está activo (muestra errores internos al público)';
            }
            if (! str_starts_with((string) config('app.url'), 'https://')) {
                $problems[] = 'APP_URL no usa https';
            }
            if (! config('session.secure')) {
                $problems[] = 'SESSION_SECURE_COOKIE no está activo';
            }
            if (config('auth.registration_enabled')) {
                $problems[] = 'el registro público está abierto';
            }
        }

        return $problems === []
            ? self::result('config', 'Configuración de producción', 'ok', app()->isProduction() ? 'Segura.' : 'Entorno "'.app()->environment().'" (no es producción).')
            : self::result('config', 'Configuración de producción', 'fail', ucfirst(implode('; ', $problems)).'.');
    }

    /** @param 'ok'|'warn'|'fail' $status */
    private static function result(string $key, string $label, string $status, string $detail): array
    {
        return compact('key', 'label', 'status', 'detail');
    }
}
