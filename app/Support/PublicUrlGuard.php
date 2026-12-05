<?php

namespace App\Support;

use Closure;

/**
 * Keeps outgoing webhooks away from the server's own network (SSRF): localhost, private ranges,
 * cloud metadata (169.254.169.254) and hosts whose DNS points there.
 *
 * The URL is checked when it is saved and again right before each delivery, and the delivery is
 * pinned to the IP that passed the check so DNS cannot change in between (rebinding).
 */
final class PublicUrlGuard
{
    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /** Cheap check without DNS, for form validation. */
    public static function hasPublicHost(string $url): bool
    {
        $host = self::host($url);
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            return false;
        }

        return filter_var($host, FILTER_VALIDATE_IP) === false || self::isPublicIp($host);
    }

    /** IP to connect to when every address the host resolves to is public; null otherwise. */
    public static function resolvePublicIp(string $url): ?string
    {
        if (! self::hasPublicHost($url)) {
            return null;
        }

        $host = self::host($url);
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::resolve($host);
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    /** cURL option that forces the connection to the checked IP while keeping the hostname for TLS. */
    public static function pinOption(string $url, string $ip): array
    {
        $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443);
        $address = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        return [CURLOPT_RESOLVE => [self::host($url).":{$port}:{$address}"]];
    }

    /** Tests replace DNS so they never depend on the network. @param (Closure(string): list<string>)|null $resolver */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    private static function host(string $url): string
    {
        return strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
    }

    private static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // 100.64.0.0/10 (carrier-grade NAT) is used inside some cloud networks and PHP treats it as public.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return (ip2long($ip) & 0xFFC00000) !== (ip2long('100.64.0.0') & 0xFFC00000);
        }

        return true;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];
        foreach ($records as $record) {
            $ips[] = $record['ip'] ?? $record['ipv6'] ?? null;
        }

        return array_values(array_filter($ips));
    }
}
