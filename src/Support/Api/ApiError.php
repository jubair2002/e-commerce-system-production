<?php

declare(strict_types=1);

namespace App\Support\Api;

use RuntimeException;

/** Ends a private API request with an error the caller may read. */
final class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly int $retryAfter = 0, // seconds
    ) {
        parent::__construct($message);
    }
}
