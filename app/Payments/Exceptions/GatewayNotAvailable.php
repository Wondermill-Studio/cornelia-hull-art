<?php

namespace App\Payments\Exceptions;

/**
 * No payment gateway can be had here as configured: the fake one asked for
 * in production, a name that is not known, or the real one before it is
 * built or without its keys. The shop cannot take payment; nothing else is
 * affected. The message names the setting, never its value.
 */
final class GatewayNotAvailable extends GatewayException {}
