<?php

namespace App\Support;

use Generator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Logical backup of the business data, independent of the database host (Supabase Free has no backups).
 *
 * One file per run in the CPE storage disk (S3 in production, next to the XML and CDR). Signed XML and CDR
 * files are not included: they already live in that storage. Restoring requires the schema to be migrated
 * and the data tables to be empty.
 *
 * Format 2 (current) is written and read as a stream, so memory stays flat however large the database grows:
 * a magic line, then one line per block of up to ROWS_PER_BLOCK rows of one table, each block gzip'd and
 * encrypted with APP_KEY on its own. The first block is the header and the last one holds the row counts,
 * so a truncated file is detected and never half-restored. All tables are read in one consistent snapshot.
 * Format 1 files (one encrypted gzip of JSON lines) are still restored.
 */
final class DatabaseBackup
{
    public const DIRECTORY = 'backups';

    public const LAST_BACKUP_CACHE_KEY = 'system:last-backup';

    public const ROWS_PER_BLOCK = 500;

    /** Runtime tables that are rebuilt on their own and must not be restored. */
    private const SKIPPED_TABLES = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
    ];

    private const FORMAT = 2;

    private const MAGIC = 'FACTURATECH-BACKUP-2';

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /** @return array{path: string, bytes: int, rows: int, tables: array<string, int>} */
    public static function create(): array
    {
        $tables = self::tablesInDependencyOrder();
        $counts = array_fill_keys($tables, 0);
        $path = self::DIRECTORY.'/facturatech-'.now()->format('Ymd-His').'.json.gz.enc';

        $file = tmpfile();
        if ($file === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal del respaldo.');
        }

        try {
            $write = function (array $block) use ($file) {
                fwrite($file, Crypt::encryptString(gzencode(json_encode($block, self::JSON), 6))."\n");
            };

            fwrite($file, self::MAGIC."\n");
            $write(['header' => [
                'format' => self::FORMAT,
                'created_at' => now()->toIso8601String(),
                'app' => config('app.name'),
                'migration' => DB::table('migrations')->max('migration'),
                'tables' => $tables,
            ]]);

            self::inSnapshot(function () use ($tables, &$counts, $write) {
                foreach ($tables as $table) {
                    $each = function ($rows) use ($table, &$counts, $write) {
                        $write(['t' => $table, 'rows' => $rows->map(fn ($row) => (array) $row)->all()]);
                        $counts[$table] += $rows->count();
                    };

                    // By id, not OFFSET: each block is an index range read, so large tables stay fast.
                    $columns = DB::getSchemaBuilder()->getColumnListing($table);
                    in_array('id', $columns, true)
                        ? DB::table($table)->chunkById(self::ROWS_PER_BLOCK, $each)
                        : DB::table($table)->orderBy($columns[0])->chunk(self::ROWS_PER_BLOCK, $each);
                }
            });

            $write(['end' => ['tables' => $counts]]);

            $bytes = fstat($file)['size'];
            rewind($file);
            if (! CpeStorage::disk()->writeStream($path, $file)) {
                throw new RuntimeException("No se pudo guardar el respaldo en {$path}.");
            }
        } finally {
            fclose($file);
        }

        $summary = ['path' => $path, 'bytes' => $bytes, 'rows' => array_sum($counts), 'tables' => $counts];
        Cache::forever(self::LAST_BACKUP_CACHE_KEY, ['path' => $path, 'bytes' => $bytes, 'rows' => $summary['rows'], 'at' => now()->toIso8601String()]);

        return $summary;
    }

    /**
     * Every table read as of the same instant, so invoices and their lines always match. Inside a transaction
     * that is already open (tests) the snapshot is that transaction's own.
     */
    private static function inSnapshot(callable $callback): void
    {
        if (DB::transactionLevel() > 0) {
            $callback();

            return;
        }

        DB::transaction(function () use ($callback) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $callback();
        });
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

        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException("No se pudo leer el respaldo {$path}.");
        }

        try {
            $first = rtrim((string) fgets($stream), "\r\n");
            $blocks = $first === self::MAGIC
                ? self::streamedBlocks($stream)
                : self::legacyBlocks($first.stream_get_contents($stream));

            $header = $blocks->current()['header'] ?? null;
            if (! is_array($header) || ! in_array($header['format'] ?? null, [1, self::FORMAT], true)) {
                throw new RuntimeException('Formato de respaldo no soportado.');
            }

            $tables = $header['tables'];
            $missing = array_diff($tables, self::tablesInDependencyOrder());
            if ($missing !== []) {
                throw new RuntimeException('Faltan tablas en la base de datos (ejecuta las migraciones primero): '.implode(', ', $missing));
            }

            $withData = array_filter($tables, fn (string $table) => DB::table($table)->exists());
            if ($withData !== []) {
                throw new RuntimeException('La base de datos ya tiene datos en: '.implode(', ', $withData).'. Restaura solo sobre una base vacía.');
            }

            $restored = array_fill_keys($tables, 0);

            // Blocks come grouped by table in dependency order, so parents are always inserted first.
            // Everything is one transaction: a damaged or truncated file leaves the database untouched.
            DB::transaction(function () use ($blocks, &$restored) {
                for ($blocks->next(); $blocks->valid(); $blocks->next()) {
                    $block = $blocks->current();
                    if (isset($block['end'])) {
                        self::assertComplete($block['end']['tables'], $restored);

                        return;
                    }
                    if ($block['rows'] !== []) {
                        DB::table($block['t'])->insert($block['rows']);
                        $restored[$block['t']] += count($block['rows']);
                    }
                }

                throw new RuntimeException('El respaldo está incompleto (el archivo se cortó): no se restauró nada.');
            });
        } finally {
            fclose($stream);
        }

        self::resetSequences($tables);

        return ['created_at' => $header['created_at'], 'tables' => $restored, 'rows' => array_sum($restored)];
    }

    /** @return Generator<int, array<string, mixed>> */
    private static function streamedBlocks($stream): Generator
    {
        while (($line = fgets($stream)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }

            yield json_decode(self::decrypt($line, base64: false), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    /**
     * Format 1, read whole as it was written, and handed out in the same blocks as format 2.
     *
     * @return Generator<int, array<string, mixed>>
     */
    private static function legacyBlocks(string $payload): Generator
    {
        $lines = explode("\n", self::decrypt($payload, base64: true));
        $header = json_decode((string) array_shift($lines), true, flags: JSON_THROW_ON_ERROR);

        yield ['header' => [...$header, 'tables' => array_keys($header['tables'] ?? [])]];

        $table = null;
        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            ['t' => $lineTable, 'r' => $row] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($rows !== [] && ($lineTable !== $table || count($rows) >= self::ROWS_PER_BLOCK)) {
                yield ['t' => $table, 'rows' => $rows];
                $rows = [];
            }
            $table = $lineTable;
            $rows[] = $row;
        }
        if ($rows !== []) {
            yield ['t' => $table, 'rows' => $rows];
        }

        yield ['end' => ['tables' => $header['tables'] ?? []]];
    }

    private static function decrypt(string $payload, bool $base64): string
    {
        try {
            $compressed = Crypt::decryptString($payload);
        } catch (DecryptException) {
            throw new RuntimeException('El respaldo está dañado o no corresponde a esta APP_KEY.');
        }

        $content = gzdecode($base64 ? (string) base64_decode($compressed) : $compressed);
        if ($content === false) {
            throw new RuntimeException('El respaldo está dañado o no corresponde a esta APP_KEY.');
        }

        return $content;
    }

    /**
     * @param  array<string, int>  $expected  row counts written by the backup
     * @param  array<string, int>  $restored
     */
    private static function assertComplete(array $expected, array $restored): void
    {
        foreach ($expected as $table => $count) {
            if (($restored[$table] ?? 0) !== (int) $count) {
                throw new RuntimeException("El respaldo no cuadra en {$table}: se esperaban {$count} filas y se leyeron ".($restored[$table] ?? 0).'. No se restauró nada.');
            }
        }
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
