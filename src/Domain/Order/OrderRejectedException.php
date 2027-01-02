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
    /** @param string[] $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
