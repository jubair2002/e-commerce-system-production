<?php
/**
 * Application traffic & bandwidth monitor.
 * Records request duration, memory, bandwidth in/out, and status code.
 * Non-blocking, 100% try/catch isolated.
 */

if (!defined('APP_INIT_TIME')) {
    define('APP_INIT_TIME', microtime(true));
}

if (!isset($GLOBALS['_t0'])) {
    $GLOBALS['_t0'] = defined('APP_INIT_TIME') ? APP_INIT_TIME : microtime(true);
}

if (!isset($GLOBALS['_bytes_out'])) {
    $GLOBALS['_bytes_out'] = 0;
}

// Start output buffering to capture response bytes if not already started
if (PHP_SAPI !== 'cli' && ob_get_level() === 0) {
    ob_start();
}

/**
 * Call once the page HTML is fully built (footer end / before exit in API files).
 * 1) saves + unlocks the session, 2) sends the response to the browser,
 * so shutdown work (traffic log, mail queue) never delays the user or the next click.
 * NOTE: Never write to $_SESSION after app_finish_response().
 */
function app_finish_response(): void
{
    static $done = false;
    if ($done || PHP_SAPI === 'cli') return;
    $done = true;

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close(); // unlock session NOW so next click never waits
    }

    $GLOBALS['_bytes_out'] = (int)(ob_get_length() ?: 0);

    // Send Server-Timing header if headers not yet sent
    if (!headers_sent()) {
        $appDur = (int)max(1, round((microtime(true) - ($GLOBALS['_t0'] ?? APP_INIT_TIME)) * 1000));
        $qCount = class_exists('DebugPDO', false) ? DebugPDO::$queryCount : 0;
        $dbDur = class_exists('DebugPDO', false) ? (int)round(DebugPDO::$totalMs) : 0;
        header("Server-Timing: app;dur={$appDur}, db;dur={$dbDur}, q;desc=\"{$qCount} queries\"");
    }

    if (function_exists('fastcgi_finish_request')) { // PHP-FPM / Nginx
        fastcgi_finish_request();
        return;
    }

    // Apache mod_php / XAMPP: flush response buffer without closing the TCP connection
    ignore_user_abort(true);
    if (!headers_sent() && ob_get_level() > 0) {
        header('Content-Length: ' . (int)ob_get_length());
    }
    while (ob_get_level() > 0) {
        @ob_end_flush();
    }
    @flush();
}

if (!function_exists('traffic_record')) {
    /**
     * Record traffic snapshot on request shutdown.
     */
    function traffic_record(bool $force = false): void
    {
        // Never run in CLI mode unless explicitly forced (for testing)
        if (PHP_SAPI === 'cli' && !$force) {
            return;
        }

        // Release session lock immediately if still active
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            $path = parse_url($uri, PHP_URL_PATH) ?: '/';

            // Skip static asset requests & healthchecks entirely
            if (
                str_starts_with($path, '/assets/') ||
                $path === '/healthz' || $path === '/readyz' ||
                str_ends_with($path, '/healthz.php') || str_ends_with($path, '/readyz.php')
            ) {
                return;
            }

            $statusCode = http_response_code() ?: 200;

            // Skip traffic DB write for 304 Not Modified availability checks
            if (str_contains($path, 'availability.php') && $statusCode === 304) {
                return;
            }

            if (!function_exists('db')) {
                return;
            }

            // Check monitor_enabled using cached settings only (zero extra query)
            $cache = function_exists('setting_cache') ? setting_cache() : [];
            if (isset($cache['monitor_enabled']) && (string)$cache['monitor_enabled'] === '0') {
                return;
            }

            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

            // Categorize area
            $area = 'storefront';
            if (str_contains($path, '/admin/') || str_ends_with($path, '/admin')) {
                $area = 'admin';
            } elseif (str_contains($path, '/api/')) {
                $area = 'api';
            }

            $rawBytes = (int)($GLOBALS['_bytes_out'] ?? 0);
            if ($rawBytes <= 0 && ob_get_level() > 0) {
                $rawBytes = (int)(ob_get_length() ?: 0);
            }
            // Fallback baseline estimate for HTTP response headers + payload if buffer was flushed
            if ($rawBytes <= 0) {
                $rawBytes = 512;
            }

            $bytesOut = $rawBytes + 320; // Include estimated HTTP headers
            $bytesIn = max(0, (int)($_SERVER['CONTENT_LENGTH'] ?? 0));
            $t0 = $GLOBALS['_t0'] ?? (defined('APP_INIT_TIME') ? APP_INIT_TIME : microtime(true));
            $durationMs = (int)max(1, round((microtime(true) - $t0) * 1000));
            $peakMem = function_exists('memory_get_peak_usage') ? memory_get_peak_usage(true) : null;

            $s2xx = ($statusCode >= 200 && $statusCode < 300) ? 1 : 0;
            $s3xx = ($statusCode >= 300 && $statusCode < 400) ? 1 : 0;
            $s4xx = ($statusCode >= 400 && $statusCode < 500) ? 1 : 0;
            $s5xx = ($statusCode >= 500) ? 1 : 0;

            $bufferedInRedis = false;
            $bufDriver = strtolower((string)(function_exists('env') ? env('TRAFFIC_BUFFER_DRIVER', 'db') : (getenv('TRAFFIC_BUFFER_DRIVER') ?: 'db')));
            if ($bufDriver === 'redis' && class_exists('ConnectionManager', false)) {
                $rClient = ConnectionManager::get('state');
                if ($rClient !== null) {
                    $bucket = date('Y-m-d H:i:00');
                    $hKey = ConnectionManager::prefix() . '{telemetry}:traffic:' . $bucket . ':' . $area;
                    $dirtyKey = ConnectionManager::prefix() . '{telemetry}:traffic:dirty';
                    $lua = "redis.call('hincrby', KEYS[1], 'requests', 1)\n"
                         . "redis.call('hincrby', KEYS[1], 'bytes_out', tonumber(ARGV[1]))\n"
                         . "redis.call('hincrby', KEYS[1], 'bytes_in', tonumber(ARGV[2]))\n"
                         . "redis.call('hincrby', KEYS[1], 'total_ms', tonumber(ARGV[3]))\n"
                         . "local curMax = tonumber(redis.call('hget', KEYS[1], 'max_ms') or '0')\n"
                         . "if tonumber(ARGV[3]) > curMax then redis.call('hset', KEYS[1], 'max_ms', ARGV[3]) end\n"
                         . "if tonumber(ARGV[4]) > 0 then redis.call('hincrby', KEYS[1], 's2xx', 1) end\n"
                         . "if tonumber(ARGV[5]) > 0 then redis.call('hincrby', KEYS[1], 's3xx', 1) end\n"
                         . "if tonumber(ARGV[6]) > 0 then redis.call('hincrby', KEYS[1], 's4xx', 1) end\n"
                         . "if tonumber(ARGV[7]) > 0 then redis.call('hincrby', KEYS[1], 's5xx', 1) end\n"
                         . "redis.call('expire', KEYS[1], 7200)\n"
                         . "redis.call('sadd', KEYS[2], ARGV[8])\n"
                         . "return 1";
                    $ok = ConnectionManager::evalLua(
                        'state',
                        $lua,
                        [$hKey, $dirtyKey],
                        [(string)$bytesOut, (string)$bytesIn, (string)$durationMs, (string)$s2xx, (string)$s3xx, (string)$s4xx, (string)$s5xx, $bucket . '|' . $area]
                    );
                    if ((int)$ok === 1) {
                        $bufferedInRedis = true;
                    }
                }
            }

            $pdo = db();

            if (!$bufferedInRedis) {
                // 1 cheap atomic upsert per minute bucket
                $stmt = $pdo->prepare(
                    "INSERT INTO traffic_minute
                      (bucket, area, requests, bytes_out, bytes_in, total_ms, max_ms, s2xx, s3xx, s4xx, s5xx)
                     VALUES
                      (DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:00'), :area, 1, :bytes_out, :bytes_in, :dur1, :dur2, :s2, :s3, :s4, :s5)
                     ON DUPLICATE KEY UPDATE
                      requests  = requests + 1,
                      bytes_out = bytes_out + VALUES(bytes_out),
                      bytes_in  = bytes_in + VALUES(bytes_in),
                      total_ms  = total_ms + VALUES(total_ms),
                      max_ms    = GREATEST(max_ms, VALUES(max_ms)),
                      s2xx      = s2xx + VALUES(s2xx),
                      s3xx      = s3xx + VALUES(s3xx),
                      s4xx      = s4xx + VALUES(s4xx),
                      s5xx      = s5xx + VALUES(s5xx)"
                );

                $stmt->execute([
                    ':area'      => $area,
                    ':bytes_out' => $bytesOut,
                    ':bytes_in'  => $bytesIn,
                    ':dur1'      => $durationMs,
                    ':dur2'      => $durationMs,
                    ':s2'        => $s2xx,
                    ':s3'        => $s3xx,
                    ':s4'        => $s4xx,
                    ':s5'        => $s5xx,
                ]);
            }

            // Track slow requests (rate-limited max once per path per minute)
            $slowThreshold = isset($cache['monitor_slow_request_ms']) ? (int)$cache['monitor_slow_request_ms'] : 1500;
            if ($durationMs >= $slowThreshold) {
                $allowSlowLog = class_exists('RateLimiter', false)
                    ? RateLimiter::attempt('slow_req:' . md5($path), 1, 60)
                    : true;
                if ($allowSlowLog) {
                    $qCount = class_exists('DebugPDO', false) ? DebugPDO::$queryCount : null;

                    $stmtSlow = $pdo->prepare(
                        "INSERT INTO slow_requests (path, method, status_code, duration_ms, query_count, peak_mem, created_at)
                         VALUES (:path, :method, :status, :dur, :qc, :mem, NOW())"
                    );
                    $stmtSlow->execute([
                        ':path'   => substr($path, 0, 255),
                        ':method' => substr($method, 0, 10),
                        ':status' => $statusCode,
                        ':dur'    => $durationMs,
                        ':qc'     => $qCount,
                        ':mem'    => $peakMem,
                    ]);
                }
            }
        } catch (Throwable $e) {
            // Log silently to monitor_error.log so traffic recording never breaks responses
            $logDir = __DIR__ . '/../storage';
            if (is_dir($logDir) && is_writable($logDir)) {
                @file_put_contents(
                    $logDir . '/monitor_error.log',
                    "[" . date('Y-m-d H:i:s') . "] Traffic record error: " . $e->getMessage() . "\n",
                    FILE_APPEND
                );
            }
        }
    }
}

if (PHP_SAPI !== 'cli') {
    register_shutdown_function('traffic_record');
}
