<?php
/**
 * Inventory ledger, atomic stock adjustments, low stock checks, and order cancellation restock.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/hooks.php';

/**
 * Adjust stock for a product or variant atomically.
 *
 * @param int $productId
 * @param int|null $variantId
 * @param int $delta Positive for restock, negative for deduction
 * @param string $reason enum: 'order','cancel_restock','manual_adjust','restock','return','correction'
 * @param int|null $orderId
 * @param string|null $note
 * @return bool True if adjusted, false if insufficient stock or invalid record
 */
function stock_adjust(
    int $productId,
    ?int $variantId,
    int $delta,
    string $reason,
    ?int $orderId = null,
    ?string $note = null,
    array $actorContext = []
): bool {
    if ($delta === 0) {
        return true;
    }

    $allowedReasons = ['order', 'cancel_restock', 'manual_adjust', 'restock', 'return', 'correction'];
    $reasonMap = [
        'manual' => 'manual_adjust',
        'cancel' => 'cancel_restock',
        'adjust' => 'manual_adjust',
    ];
    $reason = $reasonMap[$reason] ?? $reason;
    if (!in_array($reason, $allowedReasons, true)) {
        $reason = 'manual_adjust';
    }

    $pdo = db();
    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }

    try {
        // Fetch product to inspect inventory rules
        $stmtP = $pdo->prepare(
            "SELECT id, product_type, stock, track_inventory, allow_backorder, is_preorder, low_stock_threshold
             FROM products WHERE id = :id"
        );
        $stmtP->execute([':id' => $productId]);
        $product = $stmtP->fetch();

        if (!$product) {
            if (!$inTx) $pdo->rollBack();
            return false;
        }

        $trackInventory = isset($product['track_inventory']) ? (int)$product['track_inventory'] : 1;
        $allowBackorder = !empty($product['allow_backorder']);
        $isPreorder     = !empty($product['is_preorder']);

        $stockAfter = 0;

        // A pre-order only takes what is on the shelf, often nothing. Record that
        // amount, so cancelling gives back exactly what was taken.
        if ($delta < 0 && $isPreorder) {
            $stmtHand = $variantId !== null
                ? $pdo->prepare("SELECT stock FROM product_variants WHERE id = ? FOR UPDATE")
                : $pdo->prepare("SELECT stock FROM products WHERE id = ? FOR UPDATE");
            $stmtHand->execute([$variantId ?? $productId]);
            $asked = -$delta;
            $delta = -min($asked, max(0, (int)$stmtHand->fetchColumn()));
            $note  = trim((string)$note . ' (pre-order: ' . $asked . ' ordered, ' . -$delta . ' taken from stock)');
        }
        $needsStock = $delta < 0 && $trackInventory && !$allowBackorder && !$isPreorder;

        if ($variantId !== null) {
            // Check variant existence
            $stmtV = $pdo->prepare(
                "SELECT id, stock FROM product_variants WHERE id = :id AND product_id = :pid"
            );
            $stmtV->execute([':id' => $variantId, ':pid' => $productId]);
            $variant = $stmtV->fetch();

            if (!$variant) {
                if (!$inTx) $pdo->rollBack();
                return false;
            }

            // Negative delta requires atomic conditional check when tracking is enabled and backorders are disallowed
            if ($needsStock) {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE product_variants
                     SET stock = stock + :delta
                     WHERE id = :id AND (stock + :min_check) >= 0"
                );
                $stmtUpdate->execute([':delta' => $delta, ':id' => $variantId, ':min_check' => $delta]);
                if ($stmtUpdate->rowCount() === 0) {
                    if (!$inTx) $pdo->rollBack();
                    return false;
                }
            } else {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE product_variants
                     SET stock = stock + :delta
                     WHERE id = :id"
                );
                $stmtUpdate->execute([':delta' => $delta, ':id' => $variantId]);
            }

            // Retrieve updated variant stock
            $stmtAfter = $pdo->prepare("SELECT stock FROM product_variants WHERE id = :id");
            $stmtAfter->execute([':id' => $variantId]);
            $stockAfter = (int)$stmtAfter->fetchColumn();
        } else {
            // Simple product
            if ($needsStock) {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE products
                     SET stock = stock + :delta
                     WHERE id = :id AND (stock + :min_check) >= 0"
                );
                $stmtUpdate->execute([':delta' => $delta, ':id' => $productId, ':min_check' => $delta]);
                if ($stmtUpdate->rowCount() === 0) {
                    if (!$inTx) $pdo->rollBack();
                    return false;
                }
            } else {
                $stmtUpdate = $pdo->prepare(
                    "UPDATE products
                     SET stock = stock + :delta
                     WHERE id = :id"
                );
                $stmtUpdate->execute([':delta' => $delta, ':id' => $productId]);
            }

            // Retrieve updated product stock
            $stmtAfter = $pdo->prepare("SELECT stock FROM products WHERE id = :id");
            $stmtAfter->execute([':id' => $productId]);
            $stockAfter = (int)$stmtAfter->fetchColumn();
        }

        // Write inventory ledger movement
        $actorType = in_array($actorContext['actor_type'] ?? '', ['admin', 'vendor', 'system'], true)
            ? (string)$actorContext['actor_type']
            : (($reason === 'order' || $reason === 'cancel_restock') ? 'system' : 'admin');
        $vendorUserId = isset($actorContext['vendor_user_id']) && $actorContext['vendor_user_id'] !== null
            ? (int)$actorContext['vendor_user_id']
            : null;
        $userId = ($actorType === 'vendor') ? null : ($_SESSION['user']['id'] ?? null);
        $stmtMov = $pdo->prepare(
            "INSERT INTO inventory_movements (product_id, variant_id, change_qty, stock_after, reason, order_id, user_id, actor_type, vendor_user_id, note)
             VALUES (:pid, :vid, :qty, :after, :reason, :oid, :uid, :atype, :vuid, :note)"
        );
        $stmtMov->execute([
            ':pid'    => $productId,
            ':vid'    => $variantId,
            ':qty'    => $delta,
            ':after'  => $stockAfter,
            ':reason' => $reason,
            ':oid'    => $orderId,
            ':uid'    => $userId,
            ':atype'  => $actorType,
            ':vuid'   => $vendorUserId,
            ':note'   => $note,
        ]);

        $reserved = $delta > 0 ? stock_reserve_for_preorders($productId, $variantId, $stockAfter) : 0;
        $stockAfter -= $reserved;

        if (!$inTx) {
            $pdo->commit();
        }
        if ($reserved > 0) {
            hook_fire('stock.reserved', [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'units'      => $reserved,
                'stock'      => $stockAfter,
            ]);
        }

        // Post-adjustment: verify low stock and trigger hooks/notifications
        stock_check_low($productId, $variantId, $stockAfter);

        // Back-in-stock notifications when stock rises above 0
        if ($delta > 0 && $stockAfter > 0 && function_exists('mail_queue')) {
            try {
                $stBis = $pdo->prepare(
                    "SELECT id, email FROM back_in_stock_requests
                     WHERE product_id = :pid AND notified_at IS NULL
                       AND (:vid IS NULL OR variant_id IS NULL OR variant_id = :vid2)
                     LIMIT 100"
                );
                $stBis->execute([':pid' => $productId, ':vid' => $variantId, ':vid2' => $variantId]);
                $reqs = $stBis->fetchAll(PDO::FETCH_ASSOC);
                if (!empty($reqs)) {
                    $prodRow = function_exists('product_get') ? product_get($productId) : null;
                    $pName = $prodRow ? (string)$prodRow['name'] : ('Product #' . $productId);
                    $pUrl = ($prodRow && function_exists('panel_absolute_url'))
                        ? panel_absolute_url('shop', 'product/' . $prodRow['slug'])
                        : '';
                    $updBis = $pdo->prepare('UPDATE back_in_stock_requests SET notified_at = NOW() WHERE id = :id');
                    foreach ($reqs as $r) {
                        mail_queue(
                            (string)$r['email'],
                            (string)$r['email'],
                            'Back in Stock: ' . $pName,
                            '<p>Good news! <strong>' . htmlspecialchars($pName, ENT_QUOTES, 'UTF-8') . '</strong> is back in stock.</p>'
                            . ($pUrl !== '' ? '<p><a href="' . htmlspecialchars($pUrl, ENT_QUOTES, 'UTF-8') . '">View Product</a></p>' : '')
                        );
                        $updBis->execute([':id' => (int)$r['id']]);
                    }
                }
            } catch (Throwable $be) {
            }
        }

        return true;
    } catch (Throwable $e) {
        if (!$inTx) {
            $pdo->rollBack();
        }
        error_log("stock_adjust failed: " . $e->getMessage());
        return false;
    }
}

/**
 * Set units on hand aside for the pre-orders waiting for them: orders with an advance
 * first, then the oldest. They are booked like any sale, so the stock figure shows only
 * what is free to sell, and cancelling the order releases them again.
 * Runs inside the transaction of stock_adjust().
 *
 * @return int Units set aside
 */
function stock_reserve_for_preorders(int $productId, ?int $variantId, int $onHand): int
{
    if ($onHand <= 0) {
        return 0;
    }
    $pdo = db();
    try {
        // An order that is being changed right now is skipped, not waited for
        $st = $pdo->prepare(
            "SELECT o.id, o.order_number, oi.quantity
             FROM orders o JOIN order_items oi ON oi.order_id = o.id
             WHERE oi.product_id = ? AND oi.variant_id <=> ?
               AND o.is_preorder = 1 AND o.stock_restored = 0 AND o.status IN ('pending', 'processing')
             ORDER BY (o.advance_paid > 0 OR o.payment_status = 'paid') DESC, o.id
             FOR UPDATE OF o SKIP LOCKED"
        );
        $st->execute([$productId, $variantId]);
        $waiting = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S22') {
            throw $e;
        }
        // The pre-order columns do not exist yet, so nobody is waiting
        error_log('stock_reserve_for_preorders: ' . $e->getMessage());
        return 0;
    }

    // FOR SHARE reads the latest ledger, not the one from when the transaction began
    $stTaken = $pdo->prepare(
        "SELECT COALESCE(-SUM(change_qty), 0) FROM inventory_movements
         WHERE order_id = ? AND product_id = ? AND variant_id <=> ? AND reason = 'order' FOR SHARE"
    );
    $stBook = $pdo->prepare(
        "INSERT INTO inventory_movements (product_id, variant_id, change_qty, stock_after, reason, order_id, user_id, actor_type, note)
         VALUES (?, ?, ?, ?, 'order', ?, ?, 'system', ?)"
    );
    $left = $onHand;
    foreach ($waiting as $order) {
        $stTaken->execute([$order['id'], $productId, $variantId]);
        $units = min($left, (int)$order['quantity'] - (int)$stTaken->fetchColumn());
        if ($units <= 0) {
            continue;
        }
        $left -= $units;
        $stBook->execute([
            $productId, $variantId, -$units, $left, $order['id'],
            $_SESSION['user']['id'] ?? null, "Reserved for pre-order {$order['order_number']}",
        ]);
        if ($left === 0) {
            break;
        }
    }

    $reserved = $onHand - $left;
    if ($reserved > 0) {
        $table = $variantId !== null ? 'product_variants' : 'products';
        $pdo->prepare("UPDATE {$table} SET stock = stock - ? WHERE id = ?")->execute([$reserved, $variantId ?? $productId]);
    }
    return $reserved;
}

/**
 * Check if product/variant stock is at or below threshold.
 * Fires 'stock.low' hook and queues low_stock_admin email if mailer exists.
 */
function stock_check_low(int $productId, ?int $variantId, int $currentStock): void
{
    try {
        $product = product_get($productId);
        if (!\App\Domain\Catalog\Visibility::isPubliclyVisible($product, db()) || (isset($product['track_inventory']) && (int)$product['track_inventory'] === 0) || !empty($product['is_preorder'])) {
            return;
        }

        $threshold = isset($product['low_stock_threshold']) ? (int)$product['low_stock_threshold'] : 5;
        $label = $product['name'];

        if ($variantId !== null) {
            $variant = variant_get($variantId);
            if (!$variant) {
                return;
            }
            $label .= ' (' . $variant['label'] . ')';
        }

        if ($currentStock <= $threshold) {
            hook_fire('stock.low', [
                'product_id'   => $productId,
                'variant_id'   => $variantId,
                'product_name' => $product['name'],
                'label'        => $label,
                'stock'        => $currentStock,
                'threshold'    => $threshold,
            ]);

            if (function_exists('mail_queue_template')) {
                $vendorId = isset($product['vendor_id']) && $product['vendor_id'] !== null ? (int)$product['vendor_id'] : 0;
                if ($vendorId > 0) {
                    $stOwners = db()->prepare(
                        "SELECT vu.email, vu.name, v.name AS vendor_name
                         FROM vendor_users vu
                         INNER JOIN vendors v ON v.id = vu.vendor_id
                         WHERE vu.vendor_id = :vid AND vu.role = 'owner' AND vu.status = 'active' AND v.status = 'active'"
                    );
                    $stOwners->execute([':vid' => $vendorId]);
                    foreach ($stOwners->fetchAll(PDO::FETCH_ASSOC) as $vo) {
                        mail_queue_template(
                            'vendor_low_stock',
                            (string)$vo['email'],
                            (string)$vo['name'],
                            [
                                'site_name'    => function_exists('setting') ? setting('site_name', APP_NAME) : APP_NAME,
                                'vendor_name'  => (string)$vo['vendor_name'],
                                'product_name' => $label,
                                'sku'          => (string)($product['sku'] ?? ''),
                                'stock'        => (string)$currentStock,
                            ],
                            ['related_type' => 'product', 'related_id' => $productId]
                        );
                    }
                } else {
                    $adminEmail = function_exists('setting') ? setting('site_email') : 'admin@example.com';
                    if (!empty($adminEmail)) {
                        mail_queue_template(
                            'low_stock_admin',
                            $adminEmail,
                            'Admin',
                            [
                                'product_name'  => $label,
                                'current_stock' => (string)$currentStock,
                                'threshold'     => (string)$threshold,
                            ],
                            [
                                'related_type' => 'product',
                                'related_id'   => $productId,
                            ]
                        );
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log("stock_check_low error: " . $e->getMessage());
    }
}

/**
 * Restore stock for a cancelled order exactly once using the orders.stock_restored flag.
 */
function stock_restore_for_order(int $orderId): bool
{
    $pdo = db();
    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }

    try {
        // Lock order row for update
        $stmt = $pdo->prepare("SELECT id, status, stock_restored FROM orders WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            if (!$inTx) $pdo->rollBack();
            return false;
        }

        if (!empty($order['stock_restored'])) {
            // Already restored: do not restore again
            if (!$inTx) $pdo->commit();
            return false;
        }

        // Marked first, so the returned units are not set aside for this same order again
        $pdo->prepare("UPDATE orders SET stock_restored = 1 WHERE id = :id")->execute([':id' => $orderId]);

        // Fetch all items from order_items
        $stmtItems = $pdo->prepare("SELECT product_id, variant_id, quantity FROM order_items WHERE order_id = :oid");
        $stmtItems->execute([':oid' => $orderId]);
        $items = $stmtItems->fetchAll();
        $stmtTaken = $pdo->prepare(
            "SELECT -SUM(change_qty) FROM inventory_movements
             WHERE order_id = ? AND product_id = ? AND variant_id <=> ? AND reason = 'order'"
        );
        $stmtSold = $pdo->prepare("UPDATE products SET sold_count = IF(sold_count > ?, sold_count - ?, 0) WHERE id = ?");

        foreach ($items as $item) {
            $pid = (int)$item['product_id'];
            $vid = !empty($item['variant_id']) ? (int)$item['variant_id'] : null;
            $qty = (int)$item['quantity'];
            $stmtSold->execute([$qty, $qty, $pid]);

            // Give back what the order really took: a pre-order may have taken nothing
            $stmtTaken->execute([$orderId, $pid, $vid]);
            $taken = $stmtTaken->fetchColumn();
            if ($taken !== null) {
                $qty = min($qty, (int)$taken);
            }

            if ($qty > 0) {
                stock_adjust(
                    $pid,
                    $vid,
                    $qty,
                    'cancel_restock',
                    $orderId,
                    "Order #{$orderId} cancelled - stock restored"
                );
            }
        }

        if (!$inTx) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if (!$inTx) {
            $pdo->rollBack();
        }
        error_log("Failed to restore stock for order {$orderId}: " . $e->getMessage());
        return false;
    }
}
