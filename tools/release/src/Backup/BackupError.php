<?php

declare(strict_types=1);

namespace Release\Backup;

use RuntimeException;

/** A backup set, key or member that the tool refuses. Never carries key material. */
final class BackupError extends RuntimeException {}
