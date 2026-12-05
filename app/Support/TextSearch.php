<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/** Case- and accent-insensitive "contains" searches: "perez" finds "Pérez" and "PÉREZ". */
final class TextSearch
{
    private const ACCENTED = 'ÁÉÍÓÚÜÑáéíóúüñ';

    private const UNACCENTED = 'AEIOUUNaeiouun';

    public static function orContains(QueryBuilder $query, string $column, string $term): void
    {
        $query->orWhereRaw(
            "translate({$column}, ?, ?) ILIKE ?",
            [self::ACCENTED, self::UNACCENTED, '%'.self::escapeLike(Str::ascii($term)).'%'],
        );
    }

    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '\%_');
    }
}
