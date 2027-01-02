<?php

declare(strict_types=1);

namespace App\Support\Api;

use InvalidArgumentException;
use PDO;

/** Keys of the systems that may use the private API, and the log of what they did. */
final class ApiClients
{
    /** What a key may do. Placing an order starts with a quote, so the second includes the first. */
    public const SCOPES = [
        'orders.quote'  => 'Price orders',
        'orders.create' => 'Place orders',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param string[] $scopes keys of SCOPES
     * @param string[] $allowedIps addresses or CIDR ranges, empty for any
     * @return array{id: int, key: string} only a hash is stored, so the key cannot be read again
     */
    public function create(string $name, array $scopes, array $allowedIps = [], int $ratePerMinute = 60, ?int $createdBy = null): array
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Give the key a name of up to 100 characters.');
        }
        if (in_array('orders.create', $scopes, true)) {
            $scopes[] = 'orders.quote';
        }
        $scopes = array_intersect(array_keys(self::SCOPES), $scopes);
        if (!$scopes) {
            throw new InvalidArgumentException('Choose what the key may do.');
        }
        foreach ($allowedIps as $range) {
            [$address, $bits] = explode('/', $range . '/');
            $size = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;
            if (!filter_var($address, FILTER_VALIDATE_IP) || ($bits !== '' && (!ctype_digit($bits) || (int)$bits > $size)) || substr_count($range, '/') > 1 || str_ends_with($range, '/')) {
                throw new InvalidArgumentException("\"{$range}\" is not an IP address or a range like 203.0.113.0/24.");
            }
        }
        if (strlen(implode(',', $allowedIps)) > 500) {
            throw new InvalidArgumentException('That is too many IP addresses.');
        }
        if ($ratePerMinute < 1 || $ratePerMinute > 6000) {
            throw new InvalidArgumentException('The limit is 1 to 6000 requests a minute.');
        }

        $keyId = bin2hex(random_bytes(8));
        $secret = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO api_clients (name, key_id, secret_hash, scopes, allowed_ips, rate_per_minute, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$name, $keyId, hash('sha256', $secret), implode(',', $scopes), implode(',', $allowedIps), $ratePerMinute, $createdBy]);

        return ['id' => (int)$this->pdo->lastInsertId(), 'key' => "jp_{$keyId}_{$secret}"];
    }

    /** @return array<string, mixed>|null the client with this key, also when it is revoked */
    public function find(string $keyId, string $secret): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM api_clients WHERE key_id = ?');
        $st->execute([$keyId]);
        $client = $st->fetch(PDO::FETCH_ASSOC);
        return $client && hash_equals($client['secret_hash'], hash('sha256', $secret)) ? $client : null;
    }

    /** Stop a key from working, at once and for good. False when it already was. */
    public function revoke(int $id): bool
    {
        $st = $this->pdo->prepare('UPDATE api_clients SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL');
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    /** @return array<int, array<string, mixed>> working keys first, each with the time of its last request */
    public function all(): array
    {
        return $this->pdo->query(
            'SELECT c.id, c.name, c.key_id, c.scopes, c.allowed_ips, c.rate_per_minute, c.created_at, c.revoked_at,
                    (SELECT l.created_at FROM api_audit_log l WHERE l.client_id = c.id ORDER BY l.id DESC LIMIT 1) AS last_used_at
             FROM api_clients c
             ORDER BY c.revoked_at IS NOT NULL, c.id DESC'
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $entry columns of api_audit_log */
    public function log(array $entry): void
    {
        $this->pdo->prepare(
            'INSERT INTO api_audit_log (' . implode(', ', array_keys($entry)) . ') VALUES (' . implode(', ', array_fill(0, count($entry), '?')) . ')'
        )->execute(array_values($entry));
    }
}
