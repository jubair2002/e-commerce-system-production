<?php

declare(strict_types=1);

namespace App\Domain\Order;

use RuntimeException;

/**
 * The order cannot be placed for a reason the customer may be told, such as a missing
 * address or sold out stock. Any other exception is a fault and may hold internal details.
 */
final class OrderRejectedException extends RuntimeException
{
    /**
     * @param string[] $errors
     * @param string $reason 'price_changed' when the customer has to agree to a new price first
     */
    public function __construct(public readonly array $errors, public readonly string $reason = 'rejected')
    {
        parent::__construct(implode(' ', $errors));
    }
}
