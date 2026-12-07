<?php

namespace App\Payments\Exceptions;

/**
 * A message that is not believed: its signature is missing, wrong or too
 * old, or it cannot be read. Nothing in it is acted on or stored.
 */
final class MessageRefused extends GatewayException {}
