<?php
/**
 * Read-Only Email Template Audit CLI
 *
 * Scans `email_templates` rows (`subject`, `body_html`, `body_text`) for hardcoded
 * `/admin/` paths or storefront host + admin paths that should use admin URL placeholders.
 * Never modifies the database.
 *
 * Usage:
 *   php bin/audit-email-templates.php
 *   docker compose exec app php bin/audit-email-templates.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: CLI only.\n";
    exit(1);
}

require_once dirname(__DIR__) . '/config/database.php';

/**
 * Suggest the appropriate template placeholder for a given template slug/snippet.
 */
function suggest_admin_placeholder(string $slug, string $snippet): string
{
    $s = strtolower($slug . ' ' . $snippet);
    if (str_contains($s, 'review')) {
        return '{{admin_review_url}}';
    }
    if (str_contains($s, 'product') || str_contains($s, 'stock')) {
        return '{{admin_product_url}}';
    }
    if (str_contains($s, 'order')) {
        return '{{admin_order_url}}';
    }
    return '{{admin_order_url}} (or admin_absolute_url(...) in PHP)';
}

/**
 * Inspect text fields for storefront-hosted or relative /admin/ links.
 *
 * @return array<int, array{field:string, snippet:string, suggestion:string}>
 */
function audit_template_row(array $row, array $storefrontHosts): array
{
    $findings = [];
    $slug = (string)($row['slug'] ?? '');
    $hostAlts = array_map(static fn(string $h): string => preg_quote($h, '#'), $storefrontHosts);
    $hostRegex = !empty($hostAlts) ? ('https?://(?:' . implode('|', $hostAlts) . ')/admin(?:/[^\s"\'<>]*)?') : '';

    foreach (['subject', 'body_html', 'body_text'] as $field) {
        $val = (string)($row[$field] ?? '');
        if ($val === '') {
            continue;
        }

        $matched = false;
        $matchPos = 0;

        if ($hostRegex !== '' && preg_match('#' . $hostRegex . '#i', $val, $m, PREG_OFFSET_CAPTURE)) {
            $matched = true;
            $matchPos = (int)$m[0][1];
        } elseif (preg_match('#(?<![a-z0-9_])/admin(?:/[^\s"\'<>]*)?#i', $val, $m, PREG_OFFSET_CAPTURE)) {
            $matched = true;
            $matchPos = (int)$m[0][1];
        }

        if ($matched) {
            $start = max(0, $matchPos - 25);
            $snippet = substr($val, $start, 85);
            $snippet = preg_replace('/\s+/', ' ', trim((string)$snippet));
            $findings[] = [
                'field'      => $field,
                'snippet'    => (string)$snippet,
                'suggestion' => suggest_admin_placeholder($slug, (string)$snippet),
            ];
        }
    }

    return $findings;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $hosts = ['jinishpotro.store', 'www.jinishpotro.store'];
    if (defined('SITE_URL') && SITE_URL !== '') {
        $parsedHost = parse_url((string)SITE_URL, PHP_URL_HOST);
        if (is_string($parsedHost) && $parsedHost !== '' && !in_array(strtolower($parsedHost), $hosts, true)) {
            $hosts[] = strtolower($parsedHost);
        }
    }

    $pdo = db();
    // Strictly read-only query
    $rows = $pdo->query('SELECT id, slug, subject, body_html, body_text FROM email_templates ORDER BY id ASC')->fetchAll();

    $totalFindings = 0;
    echo "=== Email Templates Admin URL Audit (Read-Only) ===\n";
    echo "Checked " . count($rows) . " template(s).\n\n";

    foreach ($rows as $row) {
        $findings = audit_template_row($row, $hosts);
        foreach ($findings as $f) {
            $totalFindings++;
            printf(
                "[MATCH] slug=%s | field=%s\n        snippet: %s\n        replace: %s\n\n",
                (string)$row['slug'],
                $f['field'],
                $f['snippet'],
                $f['suggestion']
            );
        }
    }

    if ($totalFindings === 0) {
        echo "OK: No hardcoded /admin/ or storefront-host admin URLs found in email_templates.\n";
    } else {
        echo "Found {$totalFindings} field(s) referencing /admin/ directly. Update them in Admin -> Email Templates (no DB writes performed).\n";
    }

    exit(0);
}
