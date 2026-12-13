<?php

namespace App\Payments\Exceptions;

use RuntimeException;

/**
 * Something a payment provider did or failed to do. Each kind means
 * something different for what the shop holds, so each is its own class.
 * Their messages are for the log: never a buyer's details, never a secret.
 */
abstract class GatewayException extends RuntimeException {}
