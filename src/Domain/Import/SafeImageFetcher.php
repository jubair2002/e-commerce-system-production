<?php

declare(strict_types=1);

namespace App\Domain\Import;

/**
 * SSRF-safe remote image fetcher for CSV product import.
 * - Allows only http/https on ports 80/443
 * - Rejects private, loopback, link-local (169.254.169.254), and reserved IPs
 * - Disables HTTP redirects
 * - Enforces a 5 MB download cap and 5s timeout
 */
final class SafeImageFetcher
{
    public const MAX_BYTES = 5242880; // 5 MB

    public static function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Validate URL and resolve to a verified public IPv4/IPv6 address, or return null if unsafe.
     *
     * @return array{url: string, host: string, port: int, ip: string}|null
     */
    public static function validateUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $host = trim((string)($parts['host'] ?? ''), '[]');
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, [80, 443], true)) {
            return null;
        }

        // If host is already an IP literal
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host)
                ? ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $host]
                : null;
        }

        // Resolve DNS and ensure ALL returned IPs are public (prevents mixed-record bypass)
        $ips = [];
        $recordsA = @dns_get_record($host, DNS_A);
        if (is_array($recordsA)) {
            foreach ($recordsA as $r) {
                if (!empty($r['ip'])) {
                    $ips[] = (string)$r['ip'];
                }
            }
        }
        $recordsAAAA = @dns_get_record($host, DNS_AAAA);
        if (is_array($recordsAAAA)) {
            foreach ($recordsAAAA as $r) {
                if (!empty($r['ipv6'])) {
                    $ips[] = (string)$r['ipv6'];
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                $ips = $fallback;
            }
        }
        if ($ips === []) {
            return null;
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return null;
            }
        }

        return ['url' => $url, 'host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    public static function fetch(string $url): ?string
    {
        $target = self::validateUrl($url);
        if ($target === null) {
            return null;
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($target['url']);
            if ($ch === false) {
                return null;
            }
            $data = '';
            $overflow = false;
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS      => 0,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_USERAGENT      => 'Jinishpotro-Importer',
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE        => ["{$target['host']}:{$target['port']}:{$target['ip']}"],
                CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$data, &$overflow): int {
                    if (strlen($data) + strlen($chunk) > self::MAX_BYTES) {
                        $overflow = true;
                        return 0;
                    }
                    $data .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80500) {
                @curl_close($ch);
            }
            if (!$ok || $overflow || $code < 200 || $code >= 300 || strlen($data) <= 50) {
                return null;
            }
            return $data;
        }

        $ctx = stream_context_create([
            'http' => [
                'timeout'         => 5,
                'follow_location' => 0,
                'max_redirects'   => 0,
                'user_agent'      => 'Jinishpotro-Importer',
            ],
        ]);
        $imgData = @file_get_contents($target['url'], false, $ctx, 0, self::MAX_BYTES + 1);
        if ($imgData === false || strlen($imgData) <= 50 || strlen($imgData) > self::MAX_BYTES) {
            return null;
        }
        return $imgData;
    }
}
