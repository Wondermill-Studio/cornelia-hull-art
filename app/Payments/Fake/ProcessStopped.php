<?php

namespace App\Payments\Fake;

use RuntimeException;

/**
 * FAKE. Stands for the application stopping dead in the middle of a
 * request: a power cut, a killed process. It is not one of the gateway's
 * answers, and no shop code catches it, so whatever was not yet written
 * stays unwritten, as it would.
 */
final class ProcessStopped extends RuntimeException {}
