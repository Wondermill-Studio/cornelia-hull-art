<?php

namespace App\Catalog\Archive;

use RuntimeException;

/**
 * The archive, or one of its ledgers, is missing or not in the shape the
 * reader knows. The message names the ledger and what was expected, never
 * a row's contents.
 */
final class ArchiveUnreadable extends RuntimeException {}
