<?php

declare(strict_types=1);

namespace Release\Remote;

use RuntimeException;

/** An operation declined before it changed anything the site uses. */
final class Refused extends RuntimeException {}
