<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Logical backup of the business data, independent of the database host (Supabase Free has no backups).
 *
 * One file per run in the CPE storage disk (S3 in production, next to the XML and CDR):
 * gzip of JSON lines, encrypted with APP_KEY. Signed XML and CDR files are not included: they already
 * live in that storage. Restoring requires the schema to be migrated and the data tables to be empty.
 */
final class DatabaseBackup
{
    public const DIRECTORY = 'backups';

    public const LAST_BACKUP_CACHE_KEY = 'system:last-backup';

    /** Runtime tables that are rebuilt on their own and must not be restored. */
    private const SKIPPED_TABLES = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
    ];

    private const FORMAT = 1;

    /** @return array{path: string, bytes: int, rows: int, tables: array<string, int>} */
    public static function create(): array
    {
        $tables = self::tablesInDependencyOrder();
        $counts = [];
        $lines = [];

        foreach ($tables as $table) {
            $counts[$table] = 0;
            DB::table($table)->orderBy(self::orderColumn($table))->chunk(500, function ($rows) use ($table, &$counts, &$lines) {
                foreach ($rows as $row) {
                    $lines[] = json_encode(['t' => $table, 'r' => (array) $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    $counts[$table]++;
                }
            });
        }

        $header = json_encode([
            'format' => self::FORMAT,
            'created_at' => now()->toIso8601String(),
            'app' => config('app.name'),
            'migration' => DB::table('migrations')->max('migration'),
            'tables' => $counts,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $payload = Crypt::encryptString(base64_encode(gzencode($header."\n".implode("\n", $lines), 6)));
        $path = self::DIRECTORY.'/facturatech-'.now()->format('Ymd-His').'.json.gz.enc';
        CpeStorage::disk()->put($path, $payload);

        $summary = ['path' => $path, 'bytes' => strlen($payload), 'rows' => array_sum($counts), 'tables' => $counts];
        Cache::forever(self::LAST_BACKUP_CACHE_KEY, ['path' => $path, 'bytes' => $summary['bytes'], 'rows' => $summary['rows'], 'at' => now()->toIso8601String()]);

        return $summary;
    }

    /**
     * Deletes backups older than $days, always keeping the $keep most recent ones.
     *
     * @return list<string> deleted paths
     */
    public static function prune(int $days = 30, int $keep = 7): array
    {
        $files = self::list();
        $cutoff = now()->subDays($days)->format('Ymd-His');
        $deleted = [];

        foreach (array_slice($files, $keep) as $path) {
            if (self::timestamp($path) < $cutoff) {
                CpeStorage::disk()->delete($path);
                $deleted[] = $path;
            }
        }

        return $deleted;
    }

    /** @return list<string> newest first */
    public static function list(): array
    {
        $files = array_values(array_filter(
            CpeStorage::disk()->files(self::DIRECTORY),
            fn (string $path) => str_ends_with($path, '.json.gz.enc'),
        ));
        usort($files, fn (string $a, string $b) => strcmp(self::timestamp($b), self::timestamp($a)));

        return $files;
    }

    /** @return array{created_at: string, tables: array<string, int>, rows: int} */
    public static function restore(string $path): array
    {
        $disk = CpeStorage::disk();
        if (! $disk->exists($path)) {
            throw new RuntimeException("No existe el respaldo {$path}.");
        }

        $content = gzdecode(base64_decode(Crypt::decryptString((string) $disk->get($path))));
        if ($content === false) {
            throw new RuntimeException('El respaldo está dañado o no corresponde a esta APP_KEY.');
        }

        $lines = explode("\n", $content);
        $header = json_decode((string) array_shift($lines), true, flags: JSON_THROW_ON_ERROR);
        if (($header['format'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('Formato de respaldo no soportado.');
        }

        $tables = array_keys($header['tables']);
        $missing = array_diff($tables, self::tablesInDependencyOrder());
        if ($missing !== []) {
            throw new RuntimeException('Faltan tablas en la base de datos (ejecuta las migraciones primero): '.implode(', ', $missing));
        }

        $withData = array_filter($tables, fn (string $table) => DB::table($table)->exists());
        if ($withData !== []) {
            throw new RuntimeException('La base de datos ya tiene datos en: '.implode(', ', $withData).'. Restaura solo sobre una base vacía.');
        }

        DB::transaction(function () use ($lines) {
            $batch = [];
            $current = null;
            $flush = function () use (&$batch, &$current) {
                if ($batch !== []) {
                    DB::table($current)->insert($batch);
                    $batch = [];
                }
            };

            // Lines are grouped by table in dependency order, so parents are always inserted first.
            foreach ($lines as $line) {
                if ($line === '') {
                    continue;
                }
                ['t' => $table, 'r' => $row] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if ($table !== $current || count($batch) >= 500) {
                    $flush();
                    $current = $table;
                }
                $batch[] = $row;
            }
            $flush();
        });

        self::resetSequences($tables);

        return ['created_at' => $header['created_at'], 'tables' => $header['tables'], 'rows' => array_sum($header['tables'])];
    }

    /** @return list<string> */
    public static function tablesInDependencyOrder(): array
    {
        $tables = array_values(array_diff(self::allTables(), self::SKIPPED_TABLES));
        $dependsOn = array_fill_keys($tables, []);

        foreach (self::foreignKeys() as [$table, $referenced]) {
            if (isset($dependsOn[$table]) && $referenced !== $table && in_array($referenced, $tables, true)) {
                $dependsOn[$table][] = $referenced;
            }
        }

        $ordered = [];
        $visit = function (string $table, array $path = []) use (&$visit, &$ordered, $dependsOn) {
            if (in_array($table, $ordered, true) || in_array($table, $path, true)) {
                return;
            }
            foreach ($dependsOn[$table] as $parent) {
                $visit($parent, [...$path, $table]);
            }
            $ordered[] = $table;
        };
        sort($tables);
        foreach ($tables as $table) {
            $visit($table);
        }

        return $ordered;
    }

    /** @return list<string> */
    private static function allTables(): array
    {
        return array_map(
            fn ($row) => $row->table_name,
            DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'"),
        );
    }

    /** @return list<array{0: string, 1: string}> [table, referenced table] */
    private static function foreignKeys(): array
    {
        return array_map(fn ($row) => [$row->table_name, $row->referenced_table], DB::select(<<<'SQL'
            SELECT tc.table_name, ccu.table_name AS referenced_table
            FROM information_schema.table_constraints tc
            JOIN information_schema.constraint_column_usage ccu
                ON ccu.constraint_name = tc.constraint_name AND ccu.constraint_schema = tc.constraint_schema
            WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = current_schema()
        SQL));
    }

    private static function orderColumn(string $table): string
    {
        return in_array('id', DB::getSchemaBuilder()->getColumnListing($table), true)
            ? 'id'
            : DB::getSchemaBuilder()->getColumnListing($table)[0];
    }

    /** After inserting explicit ids, move each id sequence past the highest restored id. */
    private static function resetSequences(array $tables): void
    {
        foreach ($tables as $table) {
            if (! in_array('id', DB::getSchemaBuilder()->getColumnListing($table), true)) {
                continue;
            }
            $sequence = DB::selectOne('SELECT pg_get_serial_sequence(?, ?) AS name', [$table, 'id'])?->name;
            if ($sequence) {
                DB::statement("SELECT setval(?, GREATEST(COALESCE((SELECT MAX(id) FROM \"{$table}\"), 0), 1), (SELECT MAX(id) FROM \"{$table}\") IS NOT NULL)", [$sequence]);
            }
        }
    }

    private static function timestamp(string $path): string
    {
        return preg_match('/(\d{8}-\d{6})/', $path, $m) ? $m[1] : '';
    }
}
