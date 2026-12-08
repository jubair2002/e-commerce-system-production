<?php

declare(strict_types=1);

namespace App\Domain\Commission;

use PDO;

/**
 * Resolves effective commission percentage for a vendor + category.
 * Precedence:
 *   1. vendors.commission_override_pct (when non-null)
 *   2. vendor_commission_rules for category_id (walking up categories.parent_id)
 *   3. settings.vendor_default_commission_pct (fallback 10.00)
 */
final class CommissionResolver
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array{commission_pct: float, source: string, category_id: ?int}
     */
    public function resolve(int $vendorId, ?int $categoryId): array
    {
        if ($vendorId > 0) {
            $stmt = $this->pdo->prepare('SELECT commission_override_pct FROM vendors WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $vendorId]);
            $override = $stmt->fetchColumn();
            if ($override !== false && $override !== null && $override !== '') {
                return [
                    'commission_pct' => round((float)$override, 2),
                    'source'         => 'vendor',
                    'category_id'    => null,
                ];
            }
        }

        if ($categoryId !== null && $categoryId > 0) {
            $visited = [];
            $cur = $categoryId;
            $depth = 0;
            $ruleStmt = $this->pdo->prepare('SELECT commission_pct FROM vendor_commission_rules WHERE category_id = :cid LIMIT 1');
            $catStmt  = $this->pdo->prepare('SELECT parent_id FROM categories WHERE id = :cid LIMIT 1');

            while ($cur !== null && $cur > 0 && $depth < 20) {
                if (isset($visited[$cur])) {
                    break;
                }
                $visited[$cur] = true;
                $depth++;

                $ruleStmt->execute([':cid' => $cur]);
                $pct = $ruleStmt->fetchColumn();
                if ($pct !== false && $pct !== null && $pct !== '') {
                    return [
                        'commission_pct' => round((float)$pct, 2),
                        'source'         => 'category',
                        'category_id'    => $cur,
                    ];
                }

                $catStmt->execute([':cid' => $cur]);
                $parent = $catStmt->fetchColumn();
                $cur = ($parent !== false && $parent !== null && (int)$parent > 0) ? (int)$parent : null;
            }
        }

        $defStmt = $this->pdo->prepare("SELECT value FROM settings WHERE key_name = 'vendor_default_commission_pct' LIMIT 1");
        $defStmt->execute();
        $def = $defStmt->fetchColumn();
        $defaultPct = ($def !== false && $def !== null && is_numeric($def)) ? round((float)$def, 2) : 10.00;

        return [
            'commission_pct' => $defaultPct,
            'source'         => 'default',
            'category_id'    => null,
        ];
    }
}
