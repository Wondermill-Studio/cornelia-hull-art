<?php

declare(strict_types=1);

namespace Release\Core;

use RuntimeException;

/**
 * An archive, a manifest or a path that the release tool refuses.
 *
 * The message is written for the person running the tool: it names what
 * was refused and why, never a secret.
 */
final class ArchiveError extends RuntimeException {}
