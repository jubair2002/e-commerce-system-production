<?php

declare(strict_types=1);

namespace App\Seller;

use PDO;
use Throwable;

final class ActivityLogger
{
    public static function log(
        PDO $pdo,
        int $vendorId,
        ?int $vendorUserId,
        string $action,
        ?string $description = null,
        ?string $ipAddress = null
    ): void {
        if ($vendorId <= 0) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO vendor_activity_log (vendor_id, vendor_user_id, action, description, ip_address, created_at)
                 VALUES (:vid, :vuid, :action, :desc, :ip, NOW())'
            );
            $stmt->execute([
                ':vid'    => $vendorId,
                ':vuid'   => $vendorUserId,
                ':action' => mb_substr($action, 0, 100),
                ':desc'   => $description,
                ':ip'     => $ipAddress !== null ? mb_substr($ipAddress, 0, 45) : null,
            ]);
        } catch (Throwable $e) {
            // Never break primary flow on audit log write failure
        }
    }
}
