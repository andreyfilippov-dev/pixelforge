<?php

namespace App\Services;

use RuntimeException;

/**
 * The generation's price couldn't be estimated (pricing unavailable), so the balance can't be checked.
 */
class PriceUnavailableException extends RuntimeException {}
