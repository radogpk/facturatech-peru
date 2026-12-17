<?php

namespace App\Modules\Tenancy\Services;

class UbigeoCatalog
{
    /** @var array<string, array{departamento: string, provincia: string, distrito: string}>|null */
    private static ?array $cache = null;

    /**
     * Load the 6-digit INEI ubigeo catalog from database/data/ubigeos.json.
     *
     * @return array<string, array{departamento: string, provincia: string, distrito: string}>
     */
    public static function map(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $path = database_path('data/ubigeos.json');
        if (! is_file($path)) {
            return self::$cache = [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return self::$cache = is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{code: string, departamento: string, provincia: string, distrito: string}|null
     */
    public static function find(?string $code): ?array
    {
        $normalized = trim((string) $code);
        if ($normalized === '') {
            return null;
        }

        $entry = self::map()[$normalized] ?? null;
        if (! is_array($entry)) {
            return null;
        }

        return [
            'code' => $normalized,
            'departamento' => $entry['departamento'],
            'provincia' => $entry['provincia'],
            'distrito' => $entry['distrito'],
        ];
    }

    public static function exists(?string $code): bool
    {
        return self::find($code) !== null;
    }

    /**
     * @return list<array{code: string, departamento: string, provincia: string, distrito: string}>
     */
    public static function all(): array
    {
        $list = [];
        foreach (self::map() as $code => $entry) {
            $list[] = [
                'code' => (string) $code,
                'departamento' => $entry['departamento'],
                'provincia' => $entry['provincia'],
                'distrito' => $entry['distrito'],
            ];
        }

        return $list;
    }
}
