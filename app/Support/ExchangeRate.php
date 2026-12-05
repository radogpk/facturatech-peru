<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The SUNAT exchange rate of the day, to prefill documents in dollars. SUNAT publishes it as a one-line
 * text file: "dd/mm/yyyy|compra|venta|". Sales use the selling rate. If SUNAT is unreachable the user
 * types the rate, so a failure here never blocks issuing.
 */
final class ExchangeRate
{
    public const SOURCE_URL = 'https://www.sunat.gob.pe/a/txt/tipoCambio.txt';

    /** @return array{date: string, buy: float, sell: float}|null */
    public static function today(): ?array
    {
        $cached = Cache::get(self::cacheKey());
        if ($cached !== null) {
            return $cached;
        }

        $rate = self::fetch();
        if ($rate !== null) {
            Cache::put(self::cacheKey(), $rate, now()->addHours(3));
        }

        return $rate;
    }

    /** @return array{date: string, buy: float, sell: float}|null */
    public static function parse(string $body): ?array
    {
        if (preg_match('#^\s*(\d{2})/(\d{2})/(\d{4})\|(\d+\.\d+)\|(\d+\.\d+)\|#', $body, $m) !== 1) {
            return null;
        }

        $buy = (float) $m[4];
        $sell = (float) $m[5];
        if ($sell < 2 || $sell > 10) {
            return null;
        }

        return ['date' => "{$m[3]}-{$m[2]}-{$m[1]}", 'buy' => $buy, 'sell' => $sell];
    }

    /** @return array{date: string, buy: float, sell: float}|null */
    private static function fetch(): ?array
    {
        try {
            $response = Http::timeout(5)->withUserAgent('FacturaTech/1.0')->get(self::SOURCE_URL);

            return $response->successful() ? self::parse($response->body()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function cacheKey(): string
    {
        return 'exchange-rate:'.now()->timezone('America/Lima')->toDateString();
    }
}
