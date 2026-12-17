<?php
/**
 * Shared Cron Lock & Heartbeat Helper (P3.3).
 * Prevents overlapping cron runs via non-blocking flock() and records last-run heartbeat.
 */

declare(strict_types=1);

function cron_run_with_lock(string $jobName, callable $fn): int
{
    $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $jobName) ?: 'job';
    $lockPath = rtrim(sys_get_temp_dir(), '/\\') . "/jp_cron_{$safe}.lock";
    $fp = @fopen($lockPath, 'c');
    if ($fp === false) {
        fwrite(STDERR, "[cron:{$safe}] Could not open lock file {$lockPath}\n");
        return 1;
    }

    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        echo "[cron:{$safe}] Previous run still active; skipping.\n";
        fclose($fp);
        return 0;
    }

    try {
        $result = $fn();
        if (function_exists('db')) {
            try {
                db()->prepare(
                    "INSERT INTO settings (key_name, value) VALUES (:k, :v)
                     ON DUPLICATE KEY UPDATE value = :v2"
                )->execute([
                    ':k'  => "cron_heartbeat_{$safe}",
                    ':v'  => date('Y-m-d H:i:s'),
                    ':v2' => date('Y-m-d H:i:s'),
                ]);
            } catch (Throwable $e) {
            }
        }
        return is_int($result) ? $result : 0;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
