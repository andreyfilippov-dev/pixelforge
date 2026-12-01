<?php

namespace App\Services;

use RuntimeException;

/**
 * The user can't afford the generation: its maximum price is more than their available balance.
 * Amounts in micro-units.
 */
class InsufficientBalanceException extends RuntimeException
{
    public function __construct(public readonly int $required, public readonly int $available)
    {
        parent::__construct("Not enough balance: {$required} required, {$available} available.");
    }
}
