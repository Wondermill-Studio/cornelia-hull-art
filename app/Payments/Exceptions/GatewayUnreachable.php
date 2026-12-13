<?php

namespace App\Payments\Exceptions;

/**
 * The provider could not be asked about a checkout. Nothing is known, and
 * nothing is released or marked on the strength of it.
 */
final class GatewayUnreachable extends GatewayException {}
