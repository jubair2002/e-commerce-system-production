<?php
/**
 * Lightweight Google Sheets v4 API Client using Service Account JWT (RS256) + cURL.
 * Zero external composer bloat; credentials remain outside public webroot.
 */

class GoogleSheetsClient
{
    private string $clientEmail;
    private string $privateKey;
    private ?string $accessToken = null;
    private int $tokenExpiresAt = 0;

    public function __construct(string $credentialsPath)
    {
        $credentialsPath = trim($credentialsPath);
        if ($credentialsPath === '') {
            throw new RuntimeException('Service Account JSON Path is not set. Save it in Connection Settings first.');
        }
        if (!is_file($credentialsPath) || !is_readable($credentialsPath)) {
            throw new RuntimeException("Google Service Account JSON file not found or not readable at: {$credentialsPath}");
        }
        $json = json_decode((string)file_get_contents($credentialsPath), true);
        if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
            throw new RuntimeException('Invalid Google Service Account JSON structure.');
        }
        $this->clientEmail = (string)$json['client_email'];
        $this->privateKey  = (string)$json['private_key'];
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function getAccessToken(bool $readWrite = false): string
    {
        if ($this->accessToken !== null && time() < ($this->tokenExpiresAt - 30)) {
            return $this->accessToken;
        }
        if (!function_exists('openssl_sign')) {
            throw new RuntimeException('PHP OpenSSL extension is required for Service Account JWT signing.');
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Google Sheets API.');
        }

        $now = time();
        $scope = $readWrite
            ? 'https://www.googleapis.com/auth/spreadsheets'
            : 'https://www.googleapis.com/auth/spreadsheets.readonly';

        $header  = self::base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = self::base64UrlEncode(json_encode([
            'iss'   => $this->clientEmail,
            'scope' => $scope,
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ]));

        $signingInput = $header . '.' . $payload;
        $sig = '';
        if (!openssl_sign($signingInput, $sig, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Failed to sign Google OAuth2 JWT.');
        }
        $jwt = $signingInput . '.' . self::base64UrlEncode($sig);

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $code >= 400) {
            throw new RuntimeException("Google OAuth token error (HTTP {$code}): " . ($err ?: (string)$resp));
        }
        $data = json_decode((string)$resp, true);
        if (empty($data['access_token'])) {
            throw new RuntimeException('Google OAuth response missing access_token.');
        }
        $this->accessToken    = (string)$data['access_token'];
        $this->tokenExpiresAt = $now + (int)($data['expires_in'] ?? 3600);
        return $this->accessToken;
    }

    /**
     * Fetch all rows from a worksheet (e.g. "Sheet1").
     * @return array<int, array<int, string>>
     */
    public function fetchValues(string $spreadsheetId, string $worksheetName): array
    {
        $token = $this->getAccessToken(false);
        $range = rawurlencode($worksheetName);
        $url   = "https://sheets.googleapis.com/v4/spreadsheets/" . rawurlencode($spreadsheetId) . "/values/{$range}?majorDimension=ROWS";

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$token}"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $code >= 400) {
            throw new RuntimeException("Google Sheets read failed (HTTP {$code}): " . ($err ?: (string)$resp));
        }
        $data = json_decode((string)$resp, true);
        return is_array($data['values'] ?? null) ? $data['values'] : [];
    }

    /**
     * Narrow metadata writeback to specific cells (used only when writeback_enabled=1).
     * @param array<int, array{range: string, values: array}> $updates
     */
    public function batchUpdateValues(string $spreadsheetId, array $updates): void
    {
        if (empty($updates)) {
            return;
        }
        $token = $this->getAccessToken(true);
        $url   = "https://sheets.googleapis.com/v4/spreadsheets/" . rawurlencode($spreadsheetId) . "/values:batchUpdate";
        $body  = json_encode([
            'valueInputOption' => 'USER_ENTERED',
            'data'             => $updates,
        ]);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                "Authorization: Bearer {$token}",
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $code >= 400) {
            throw new RuntimeException("Google Sheets writeback failed (HTTP {$code}): " . ($err ?: (string)$resp));
        }
    }
}
