<?php

namespace App\Services;

use App\Models\Order;
use RuntimeException;

/**
 * The user already has an active order with exactly the same request data (same hashsum).
 */
class DuplicateOrderException extends RuntimeException
{
    public function __construct(public readonly Order $existing)
    {
        parent::__construct("Order {$existing->id} already has the same data.");
    }
}
