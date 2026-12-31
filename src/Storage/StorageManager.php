<?php

namespace App\Storage;

use PDO;
use RuntimeException;
use InvalidArgumentException;
use Throwable;

class StorageManager
{
    private static ?self $instance = null;

    private StorageConfig $config;
    private ?StorageInterface $primaryDriver = null;
    private ?StorageInterface $fallbackDriver = null;
    private ?PDO $pdo = null;

    // Standard purpose limits in bytes
    public const MAX_SIZES = [
        'avatar'   => 15 * 1024 * 1024,  // 15 MB (auto-compressed to lightweight 400x400 WebP)
        'branding' => 2 * 1024 * 1024,   // 2 MB
        'banner'   => 50 * 1024 * 1024,  // 50 MB (supports HD images and MP4/WebM videos)
        'product'  => 10 * 1024 * 1024,  // 10 MB
        'document' => 10 * 1024 * 1024,  // 10 MB
        'default'  => 10 * 1024 * 1024,  // 10 MB
    ];

    // Allowed MIME types per purpose
    public const ALLOWED_MIMES = [
        'avatar'   => ['image/jpeg', 'image/png', 'image/webp'],
        'branding' => ['image/png', 'image/jpeg', 'image/webp', 'image/x-icon', 'image/vnd.microsoft.icon', 'image/svg+xml'],
        'banner'   => ['image/jpeg', 'image/png', 'image/webp', 'video/mp4', 'video/webm'],
        'product'  => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        'document' => ['application/pdf', 'application/json', 'text/csv', 'text/plain'],
    ];

    // Responsive WebP variants generated per purpose: label => target width in px
    public const VARIANT_SIZES = [
        'product'  => ['thumb' => 300, 'card' => 600, 'detail' => 1200],
        'banner'   => ['mobile' => 800, 'desktop' => 1600],
        'branding' => ['thumb' => 300],
    ];

    // How long a variant lookup is remembered, so page renders do not query storage per image
    private const VARIANT_FOUND_TTL   = 30 * 86400;
    private const VARIANT_MISSING_TTL = 86400;

    /** @var array<string, bool> Variant lookups already resolved during this request */
    private array $variantExists = [];

    public const MIME_EXTENSIONS = [
        'image/jpeg'               => 'jpg',
        'image/pjpeg'              => 'jpg',
        'image/png'                => 'png',
        'image/x-png'              => 'png',
        'image/webp'               => 'webp',
        'image/gif'                => 'gif',
        'image/svg+xml'            => 'svg',
        'image/x-icon'             => 'ico',
        'image/vnd.microsoft.icon' => 'ico',
        'video/mp4'                => 'mp4',
        'video/webm'               => 'webm',
        'application/pdf'          => 'pdf',
        'application/json'         => 'json',
        'text/csv'                 => 'csv',
        'text/plain'               => 'txt',
    ];

    public function __construct(?StorageConfig $config = null, ?PDO $pdo = null)
    {
        $this->config = $config ?? new StorageConfig();
        $this->pdo    = $pdo;

        $this->initDrivers();
    }

    public static function getInstance(?PDO $pdo = null): self
    {
        if (self::$instance === null) {
            $pdoInstance = $pdo ?: (function_exists('db') ? db() : null);
            self::$instance = new self(null, $pdoInstance);
        }
        return self::$instance;
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    private function getPdo(): PDO
    {
        if ($this->pdo === null) {
            if (function_exists('db')) {
                $this->pdo = db();
            } else {
                throw new RuntimeException("Database PDO connection is required for StorageManager database operations.");
            }
        }
        return $this->pdo;
    }

    private function initDrivers(): void
    {
        $primaryName = $this->config->getPrimaryDriver();
        $this->primaryDriver = $this->createDriver($primaryName);

        $fallbackName = $this->config->getFallbackDriver();
        if ($fallbackName !== 'none' && $fallbackName !== $primaryName) {
            $this->fallbackDriver = $this->createDriver($fallbackName);
        }
    }

    private function createDriver(string $name): StorageInterface
    {
        if ($name === 'local') {
            $cfg = $this->config->getLocalConfig();
            return new LocalStorage($cfg['base_path'], $cfg['base_url'], $cfg['app_key']);
        }

        if ($name === 's3') {
            $cfg = $this->config->getS3Config();
            return new S3Storage($cfg);
        }

        throw new InvalidArgumentException("Unsupported storage driver: '{$name}'");
    }

    public function getPrimaryDriver(): StorageInterface
    {
        if (!$this->primaryDriver) {
            $this->initDrivers();
        }
        return $this->primaryDriver;
    }

    public function getFallbackDriver(): ?StorageInterface
    {
        return $this->fallbackDriver;
    }

    public function getDriver(string $name): StorageInterface
    {
        if ($this->primaryDriver && $this->primaryDriver->getProviderName() === $name) {
            return $this->primaryDriver;
        }
        if ($this->fallbackDriver && $this->fallbackDriver->getProviderName() === $name) {
            return $this->fallbackDriver;
        }
        return $this->createDriver($name);
    }

    /**
     * Generate secure storage key: {purpose}/{yyyy}/{mm}/{slug}-{short-hex}.{ext}
     * When $vendorId > 0, prefixes with vendors/{vendorId}/products/ (or vendors/{vendorId}/{purpose}/).
     */
    public function generateStorageKey(string $purpose, string $ext, ?string $originalName = null, ?int $vendorId = null): string
    {
        $purpose = preg_replace('/[^a-z0-9_-]/i', '', strtolower($purpose)) ?: 'misc';
        $year    = date('Y');
        $month   = date('m');
        $ext     = ltrim(strtolower($ext), '.');

        $prefix = $purpose;
        if ($vendorId !== null && $vendorId > 0) {
            $sub = ($purpose === 'product') ? 'products' : $purpose;
            $prefix = "vendors/{$vendorId}/{$sub}";
        }

        if ($originalName !== null && $originalName !== '') {
            $base = pathinfo($originalName, PATHINFO_FILENAME);
            $slug = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '-', $base), '-'));
            if ($slug !== '') {
                $slug = substr($slug, 0, 48);
                $slug = rtrim($slug, '-');
                $shortHex = bin2hex(random_bytes(4));
                return "{$prefix}/{$year}/{$month}/{$slug}-{$shortHex}.{$ext}";
            }
        }

        $random = bin2hex(random_bytes(16));
        return "{$prefix}/{$year}/{$month}/{$random}.{$ext}";
    }

    /**
     * Store an uploaded file with rigorous validation, sanitization, and fallback write logic.
     *
     * @param string $purpose e.g. 'avatar', 'product', 'banner', 'branding', 'document'
     * @param array $file $_FILES element with 'tmp_name', 'name', 'size', 'error'
     * @param array $options ['owner_type' => string, 'owner_id' => int, 'visibility' => 'public'|'private', 'is_test' => bool]
     * @return array
     */
    public function storeUploadedFile(string $purpose, array $file, array $options = []): array
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            $msg = function_exists('upload_error_message') ? upload_error_message($error) : "Upload error code {$error}";
            throw new RuntimeException($msg);
        }

        $tmpName = $file['tmp_name'] ?? '';
        if (empty($tmpName) || !file_exists($tmpName)) {
            throw new RuntimeException("Uploaded temporary file not found.");
        }

        // Validate is_uploaded_file unless explicitly running in test/cli mode
        $isTest = !empty($options['is_test']);
        if (!$isTest && !is_uploaded_file($tmpName)) {
            throw new RuntimeException("Security violation: file was not uploaded via HTTP POST.");
        }

        $originalName = basename((string)($file['name'] ?? 'file'));
        $fileSize     = (int)($file['size'] ?? filesize($tmpName));

        // 1. Max Size Check
        $maxAllowed = self::MAX_SIZES[$purpose] ?? self::MAX_SIZES['default'];
        if ($fileSize > $maxAllowed) {
            $mb = round($maxAllowed / (1024 * 1024), 1);
            throw new RuntimeException("File exceeds maximum allowed size of {$mb} MB.");
        }

        $vendorId = !empty($options['vendor_id']) ? (int)$options['vendor_id'] : null;
        if ($vendorId !== null && $vendorId > 0) {
            $pdoQ = $this->getPdo();
            $stQ = $pdoQ->prepare('SELECT storage_quota_bytes FROM vendors WHERE id = :vid LIMIT 1');
            $stQ->execute([':vid' => $vendorId]);
            $quota = (int)($stQ->fetchColumn() ?: 0);
            if ($quota > 0) {
                $stUsed = $pdoQ->prepare("SELECT COALESCE(SUM(size), 0) FROM files WHERE vendor_id = :vid AND status <> 'deleted'");
                $stUsed->execute([':vid' => $vendorId]);
                $used = (int)$stUsed->fetchColumn();
                if (($used + $fileSize) > $quota) {
                    $usedMb  = round($used / (1024 * 1024), 2);
                    $quotaMb = round($quota / (1024 * 1024), 2);
                    throw new RuntimeException("Storage quota exceeded ({$usedMb} MB used of {$quotaMb} MB allowed).");
                }
            }
        }

        // 2. Strict MIME Type Detection via fileinfo
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = finfo_file($finfo, $tmpName);
        if (PHP_VERSION_ID < 80500) {
            @finfo_close($finfo);
        }

        $allowedList = self::ALLOWED_MIMES[$purpose] ?? self::ALLOWED_MIMES['product'];
        if (!in_array($detectedMime, $allowedList, true)) {
            throw new RuntimeException("Invalid file format detected: {$detectedMime}. Format not allowed for {$purpose}.");
        }

        // 3. For images, verify image integrity with getimagesize
        $width = null;
        $height = null;
        $isImage = str_starts_with($detectedMime, 'image/') && $detectedMime !== 'image/svg+xml';
        if ($isImage) {
            $imgInfo = ImageProcessor::inspect($tmpName);
            if (!$imgInfo) {
                throw new RuntimeException("Corrupted or invalid image file uploaded.");
            }
            $width  = $imgInfo['width'];
            $height = $imgInfo['height'];
        }

        // 4. Sanitize SVG files to block XSS payloads if branding SVG
        if ($detectedMime === 'image/svg+xml') {
            $svgContent = (string)file_get_contents($tmpName);
            if (preg_match('/<script|javascript:|onload=|onerror=|onclick=/i', $svgContent)) {
                throw new RuntimeException("Security violation: SVG file contains potentially malicious active script content.");
            }
        }

        // 5. Image Transformation & EXIF Stripping
        $sourceToStore = $tmpName;
        $tempCleanup   = null;
        $finalMime     = $detectedMime;

        if ($purpose === 'avatar' && $isImage) {
            // Square crop, resize to 400x400, re-encode to WebP
            $proc = ImageProcessor::processAvatar($tmpName, 400, 85);
            $sourceToStore = $proc['temp_path'];
            $tempCleanup   = $proc['temp_path'];
            $finalMime     = $proc['mime_type'];
            $width         = $proc['width'];
            $height        = $proc['height'];
            $fileSize      = $proc['size'];
        } elseif ($purpose === 'product' && $isImage && function_exists('imagewebp')) {
            // Re-encode to clean WebP and strip EXIF
            $proc = ImageProcessor::processProductImage($tmpName, 1800, 85);
            $sourceToStore = $proc['temp_path'];
            $tempCleanup   = $proc['temp_path'];
            $finalMime     = $proc['mime_type'];
            $width         = $proc['width'];
            $height        = $proc['height'];
            $fileSize      = $proc['size'];
        }

        // 6. Determine final safe extension
        $safeExt = self::MIME_EXTENSIONS[$finalMime] ?? 'bin';
        $storageKey = $this->generateStorageKey($purpose, $safeExt, $originalName, $vendorId);
        $checksum = hash_file('sha256', $sourceToStore);
        $visibility = $options['visibility'] ?? 'public';

        // 7. Store using Primary Driver with automatic Fallback
        $primary = $this->getPrimaryDriver();
        $fallback = $this->getFallbackDriver();

        $activeProvider = $primary->getProviderName();
        $syncStatus = 'synced';
        $putSuccess = false;

        $opts = [
            'mime_type'  => $finalMime,
            'visibility' => $visibility,
            'metadata'   => [
                'original_name' => substr($originalName, 0, 100),
                'purpose'       => $purpose,
                'checksum'      => $checksum,
            ],
        ];

        try {
            $putSuccess = $primary->put($storageKey, $sourceToStore, $opts);
        } catch (Throwable $e) {
            error_log("[StorageManager] Primary driver '{$activeProvider}' failed: " . $e->getMessage());
            $putSuccess = false;
        }

        if (!$putSuccess) {
            if ($fallback) {
                $activeProvider = $fallback->getProviderName();
                $syncStatus = 'pending';
                try {
                    $putSuccess = $fallback->put($storageKey, $sourceToStore, $opts);
                } catch (Throwable $e) {
                    error_log("[StorageManager] Fallback driver '{$activeProvider}' failed: " . $e->getMessage());
                    $putSuccess = false;
                }
            }
        }

        // If storage failed on all drivers, clean up temp file and throw
        if (!$putSuccess) {
            if ($tempCleanup && file_exists($tempCleanup)) {
                @unlink($tempCleanup);
            }
            throw new RuntimeException("Storage failure: unable to write file to primary or fallback storage providers.");
        }

        // 8. Record in database `files` table
        $pdo = $this->getPdo();
        $bucket = ($activeProvider === 's3' && method_exists($this->getDriver('s3'), 'getBucket'))
            ? $this->getDriver('s3')->getBucket()
            : null;

        $ownerType = $options['owner_type'] ?? null;
        $ownerId   = !empty($options['owner_id']) ? (int)$options['owner_id'] : null;

        $stmt = $pdo->prepare(
            "INSERT INTO files (
                vendor_id, storage_key, provider, bucket, original_name, mime_type, size,
                checksum_sha256, width, height, visibility, purpose, owner_type, owner_id,
                status, sync_status, created_at, updated_at
            ) VALUES (
                :vid, :key, :provider, :bucket, :orig, :mime, :size,
                :sha, :w, :h, :vis, :purpose, :otype, :oid,
                'ready', :sync, NOW(), NOW()
            )"
        );

        $stmt->execute([
            ':vid'      => $vendorId,
            ':key'      => $storageKey,
            ':provider' => $activeProvider,
            ':bucket'   => $bucket,
            ':orig'     => $originalName,
            ':mime'     => $finalMime,
            ':size'     => $fileSize,
            ':sha'      => $checksum,
            ':w'        => $width,
            ':h'        => $height,
            ':vis'      => $visibility,
            ':purpose'  => $purpose,
            ':otype'    => $ownerType,
            ':oid'      => $ownerId,
            ':sync'     => $syncStatus,
        ]);

        $fileId = (int)$pdo->lastInsertId();

        // 9. Generate responsive variants if applicable, then drop the processed temp file they are built from
        if ($isImage && $fileId) {
            $this->generateResponsiveVariants($purpose, $storageKey, $sourceToStore, $activeProvider);
        }
        if ($tempCleanup && file_exists($tempCleanup)) {
            @unlink($tempCleanup);
        }

        $activeDriver = $this->getDriver($activeProvider);
        $publicUrl = ($visibility === 'public')
            ? $activeDriver->publicUrl($storageKey)
            : $activeDriver->signedUrl($storageKey, 3600);

        return [
            'id'          => $fileId,
            'storage_key' => $storageKey,
            'provider'    => $activeProvider,
            'url'         => $publicUrl,
            'original_name' => $originalName,
            'mime_type'   => $finalMime,
            'size'        => $fileSize,
            'width'       => $width,
            'height'      => $height,
            'checksum'    => $checksum,
            'sync_status' => $syncStatus,
        ];
    }

    /**
     * Generate responsive WebP variants for a stored image. Returns the number stored.
     */
    private function generateResponsiveVariants(string $purpose, string $parentKey, string $sourcePath, string $provider): int
    {
        $driver = $this->getDriver($provider);
        $stored = 0;

        foreach (self::VARIANT_SIZES[$purpose] ?? [] as $label => $targetW) {
            $variant = ImageProcessor::generateVariant($sourcePath, $targetW, 82);
            if (!$variant) {
                continue;
            }
            $variantKey = self::variantKey($parentKey, $label);
            $ok = $driver->put($variantKey, $variant['temp_path'], [
                'mime_type'  => 'image/webp',
                'visibility' => 'public',
            ]);
            @unlink($variant['temp_path']);
            if ($ok) {
                $this->rememberVariant($provider, $variantKey, true);
                $stored++;
            }
        }

        return $stored;
    }

    /**
     * Create the variants an already-stored image is missing (used by bin/backfill-image-variants.php).
     *
     * @param array $row Row from the `files` table
     * @return array{missing: string[], created: int}
     */
    public function backfillVariants(array $row, bool $dryRun = false): array
    {
        $purpose  = (string)$row['purpose'];
        $provider = (string)$row['provider'];
        $key      = (string)$row['storage_key'];
        $driver   = $this->getDriver($provider);

        $missing = [];
        foreach (array_keys(self::VARIANT_SIZES[$purpose] ?? []) as $label) {
            $variantKey = self::variantKey($key, $label);
            $exists = $driver->exists($variantKey);
            if ($exists) {
                $this->rememberVariant($provider, $variantKey, true);
            } else {
                $missing[] = $label;
            }
        }
        if ($dryRun || empty($missing)) {
            return ['missing' => $missing, 'created' => 0];
        }

        $stream = $driver->getStream($key);
        if (!is_resource($stream)) {
            throw new RuntimeException("Could not read original image '{$key}' from {$provider}.");
        }
        $tmp = tempnam(sys_get_temp_dir(), 'backfill_');
        try {
            file_put_contents($tmp, $stream);
            return ['missing' => $missing, 'created' => $this->generateResponsiveVariants($purpose, $key, $tmp, $provider)];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            @unlink($tmp);
        }
    }

    private static function variantKey(string $parentKey, string $label): string
    {
        $pathInfo = pathinfo($parentKey);
        return "{$pathInfo['dirname']}/{$pathInfo['filename']}_{$label}.webp";
    }

    private static function variantCacheKey(string $provider, string $variantKey): string
    {
        return "storage:variant:{$provider}:" . md5($variantKey);
    }

    private function rememberVariant(string $provider, string $variantKey, bool $exists): void
    {
        $cacheKey = self::variantCacheKey($provider, $variantKey);
        $this->variantExists[$cacheKey] = $exists;
        if (class_exists('\\FileCache')) {
            \FileCache::set($cacheKey, $exists ? 1 : 0, $exists ? self::VARIANT_FOUND_TTL : self::VARIANT_MISSING_TTL);
        }
    }

    /**
     * Whether a variant exists, remembered across requests. On S3 every uncached lookup is a
     * blocking network round trip, and listing pages need one per product image.
     */
    private function variantExists(StorageInterface $driver, string $variantKey): bool
    {
        $provider = $driver->getProviderName();
        $cacheKey = self::variantCacheKey($provider, $variantKey);
        if (isset($this->variantExists[$cacheKey])) {
            return $this->variantExists[$cacheKey];
        }

        $cached = class_exists('\\FileCache') ? \FileCache::get($cacheKey) : null;
        if ($cached !== null) {
            return $this->variantExists[$cacheKey] = ((int)$cached === 1);
        }

        $exists = $driver->exists($variantKey);
        $this->rememberVariant($provider, $variantKey, $exists);
        return $exists;
    }

    /**
     * Delete a file: soft-delete row in database, then delete from storage.
     */
    public function deleteFile(int $fileId, bool $purgeStorageImmediately = true): bool
    {
        $pdo = $this->getPdo();
        $stmt = $pdo->prepare("SELECT * FROM files WHERE id = :id AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([':id' => $fileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return false;
        }

        // Soft delete row
        $stmtDel = $pdo->prepare("UPDATE files SET status = 'deleted', deleted_at = NOW() WHERE id = :id");
        $stmtDel->execute([':id' => $fileId]);

        if ($purgeStorageImmediately) {
            try {
                $driver = $this->getDriver($row['provider']);
                $driver->delete($row['storage_key']);

                // Delete responsive variants
                foreach (array_keys(self::VARIANT_SIZES[$row['purpose']] ?? []) as $sizeLabel) {
                    $variantKey = self::variantKey($row['storage_key'], $sizeLabel);
                    $driver->delete($variantKey);
                    $this->rememberVariant($row['provider'], $variantKey, false);
                }
            } catch (Throwable $e) {
                error_log("[StorageManager::deleteFile] Error purging object from storage: " . $e->getMessage());
            }
        }

        return true;
    }

    /**
     * Resolve public or signed URL for a file row, ID, or legacy path.
     */
    public function getUrl($fileOrId, array $opts = []): string
    {
        if (empty($fileOrId)) {
            return $opts['fallback'] ?? '';
        }

        // 1. If integer ID provided
        if (is_numeric($fileOrId)) {
            $pdo = $this->getPdo();
            $stmt = $pdo->prepare("SELECT * FROM files WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => (int)$fileOrId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $this->formatUrlFromRow($row, $opts);
            }
            return $opts['fallback'] ?? '';
        }

        // 2. If array row provided
        if (is_array($fileOrId) && isset($fileOrId['storage_key'], $fileOrId['provider'])) {
            return $this->formatUrlFromRow($fileOrId, $opts);
        }

        // 3. If string provided (could be storage key or legacy filename)
        if (is_string($fileOrId)) {
            $key = trim($fileOrId);
            if (str_starts_with($key, 'http://') || str_starts_with($key, 'https://') || str_starts_with($key, 'data:')) {
                if (function_exists('is_https') && is_https() && str_starts_with($key, 'http://')) {
                    $key = 'https://' . substr($key, 7);
                }
                return $key;
            }

            // Check if key exists in `files` table
            $pdo = $this->getPdo();
            $stmt = $pdo->prepare("SELECT * FROM files WHERE storage_key = :k OR original_name = :orig LIMIT 1");
            $stmt->execute([':k' => $key, ':orig' => basename($key)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $this->formatUrlFromRow($row, $opts);
            }

            // Backwards compatibility: deliver via Primary driver public URL or local URL
            $pubUrl = $this->getPrimaryDriver()->publicUrl($key);
            if (function_exists('is_https') && is_https() && str_starts_with($pubUrl, 'http://')) {
                $pubUrl = 'https://' . substr($pubUrl, 7);
            }
            return $pubUrl;
        }

        return $opts['fallback'] ?? '';
    }

    private function formatUrlFromRow(array $row, array $opts = []): string
    {
        $driver = $this->getDriver($row['provider']);
        $key = $row['storage_key'];

        // If specific responsive size requested
        $sizeLabel = (($opts['size'] ?? '') === 'thumbnail') ? 'thumb' : (string)($opts['size'] ?? '');
        if (isset(self::VARIANT_SIZES[$row['purpose'] ?? ''][$sizeLabel])) {
            // Only use variant key if it actually exists in storage; otherwise fall back safely to original key
            $variantKey = self::variantKey($key, $sizeLabel);
            if ($this->variantExists($driver, $variantKey)) {
                $key = $variantKey;
            }
        }

        if (($row['visibility'] ?? 'public') === 'private') {
            $ttl = (int)($opts['ttl'] ?? 3600);
            $url = $driver->signedUrl($key, $ttl);
        } else {
            $url = $driver->publicUrl($key);
        }

        if (function_exists('is_https') && is_https() && str_starts_with($url, 'http://')) {
            $url = 'https://' . substr($url, 7);
        }

        return $url;
    }
}
