<?php
/**
 * Cloudflare Turnstile server-side verification and configuration helpers.
 */

if (!function_exists('turnstile_site_key')) {
    function turnstile_site_key(): string
    {
        return trim((string)(function_exists('env') ? env('TURNSTILE_SITE_KEY', '') : (getenv('TURNSTILE_SITE_KEY') ?: '')));
    }
}

if (!function_exists('turnstile_secret_key')) {
    function turnstile_secret_key(): string
    {
        return trim((string)(function_exists('env') ? env('TURNSTILE_SECRET_KEY', '') : (getenv('TURNSTILE_SECRET_KEY') ?: '')));
    }
}

if (!function_exists('turnstile_enabled')) {
    /**
     * Enabled when TURNSTILE_ENABLED=true, or automatically when both keys are
     * configured and TURNSTILE_ENABLED is not explicitly set to false.
     */
    function turnstile_enabled(): bool
    {
        $flag = function_exists('env') ? env('TURNSTILE_ENABLED', null) : getenv('TURNSTILE_ENABLED');
        if ($flag === false || $flag === 'false' || $flag === '0') {
            return false;
        }
        if ($flag === true || $flag === 'true' || $flag === '1') {
            return true;
        }

        return turnstile_site_key() !== '' && turnstile_secret_key() !== '';
    }
}

if (!function_exists('turnstile_verify')) {
    /**
     * Verify a Cloudflare Turnstile response token via siteverify.
     * Fails closed on missing token, missing secret, transport error, or mismatch.
     *
     * @param callable|null $httpPost Optional transport override fn(string $url, array $fields, int $timeout): ?string
     * @return array{ok: bool, error: string, codes: string[]}
     */
    function turnstile_verify(
        string $token,
        string $remoteIp = '',
        ?callable $httpPost = null,
        string $expectedAction = 'admin_login',
        ?string $expectedHost = null
    ): array {
        $token = trim($token);
        if ($token === '') {
            return [
                'ok'    => false,
                'error' => 'Please complete the security verification challenge.',
                'codes' => ['missing-input-response'],
            ];
        }

        // Cloudflare Turnstile tokens are capped at 2048 characters.
        if (strlen($token) > 2048) {
            return [
                'ok'    => false,
                'error' => 'Security verification token is invalid. Please try again.',
                'codes' => ['invalid-input-response'],
            ];
        }

        $secret = turnstile_secret_key();
        if ($secret === '') {
            error_log('[Turnstile] Verification rejected: TURNSTILE_SECRET_KEY is not configured.');
            return [
                'ok'    => false,
                'error' => 'Security verification is not configured. Contact an administrator.',
                'codes' => ['missing-input-secret'],
            ];
        }

        $fields = [
            'secret'   => $secret,
            'response' => $token,
        ];
        if ($remoteIp !== '' && filter_var($remoteIp, FILTER_VALIDATE_IP)) {
            $fields['remoteip'] = $remoteIp;
        }

        $timeout = (int)(function_exists('env') ? env('TURNSTILE_TIMEOUT', 5) : (getenv('TURNSTILE_TIMEOUT') ?: 5));
        $timeout = max(2, min(15, $timeout));
        $endpoint = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

        $rawBody = null;
        if ($httpPost !== null) {
            $rawBody = $httpPost($endpoint, $fields, $timeout);
        } elseif (function_exists('curl_init')) {
            $ch = curl_init($endpoint);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => http_build_query($fields),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => $timeout,
                    CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
                ]);
                $resp = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlErr = curl_error($ch);
                if (PHP_VERSION_ID < 80500) {
                    curl_close($ch);
                }
                if (is_string($resp) && $httpCode >= 200 && $httpCode < 300) {
                    $rawBody = $resp;
                } else {
                    error_log("[Turnstile] siteverify request failed (HTTP {$httpCode}): {$curlErr}");
                }
            }
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'  => 'POST',
                    'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                    'content' => http_build_query($fields),
                    'timeout' => $timeout,
                ],
                'ssl' => [
                    'verify_peer'      => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $resp = @file_get_contents($endpoint, false, $ctx);
            if (is_string($resp)) {
                $rawBody = $resp;
            }
        }

        if (!is_string($rawBody) || $rawBody === '') {
            return [
                'ok'    => false,
                'error' => 'Could not verify security challenge with Cloudflare. Please try again.',
                'codes' => ['siteverify-unreachable'],
            ];
        }

        $decoded = json_decode($rawBody, true);
        if (!is_array($decoded)) {
            return [
                'ok'    => false,
                'error' => 'Invalid response from security verification service. Please try again.',
                'codes' => ['invalid-json'],
            ];
        }

        $codes = [];
        if (isset($decoded['error-codes']) && is_array($decoded['error-codes'])) {
            $codes = array_values(array_map('strval', $decoded['error-codes']));
        }

        if (($decoded['success'] ?? false) !== true) {
            return [
                'ok'    => false,
                'error' => 'Security verification failed or expired. Please try again.',
                'codes' => $codes ?: ['verification-failed'],
            ];
        }

        // Prevent cross-action token reuse when Turnstile returns an action.
        if ($expectedAction !== '' && !empty($decoded['action']) && (string)$decoded['action'] !== $expectedAction) {
            return [
                'ok'    => false,
                'error' => 'Security verification action mismatch. Please reload and try again.',
                'codes' => ['action-mismatch'],
            ];
        }

        // Optional strict hostname validation to block token replay from other domains.
        $verifyHostRaw = function_exists('env') ? env('TURNSTILE_VERIFY_HOSTNAME', false) : getenv('TURNSTILE_VERIFY_HOSTNAME');
        $verifyHost = ($verifyHostRaw === true || $verifyHostRaw === 'true' || $verifyHostRaw === '1');
        if ($verifyHost) {
            $host = $expectedHost ?? (string)($_SERVER['HTTP_HOST'] ?? '');
            $hostOnly = strtolower(explode(':', $host)[0]);
            $respHost = strtolower((string)($decoded['hostname'] ?? ''));
            if ($hostOnly === '' || $respHost === '' || $respHost !== $hostOnly) {
                return [
                    'ok'    => false,
                    'error' => 'Security verification hostname mismatch. Please reload and try again.',
                    'codes' => ['hostname-mismatch'],
                ];
            }
        }

        return [
            'ok'    => true,
            'error' => '',
            'codes' => $codes,
        ];
    }
}
