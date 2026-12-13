<?php

namespace Tests\Feature\Atelier;

use App\Photos\Conversion\ConversionFailed;
use App\Photos\Conversion\ConversionResult;
use App\Photos\Conversion\PhotoConverter;

/**
 * The real converter, except that it cannot make the sizes of the files
 * whose fingerprints it is given.
 */
class FailingConverter extends PhotoConverter
{
    /** @var list<string> */
    public static array $fails = [];

    public function convert(string $sourcePath, string $kind, string $directory): ConversionResult
    {
        if (in_array(hash_file('sha256', $sourcePath), self::$fails, true)) {
            throw new ConversionFailed('unreadable');
        }

        return parent::convert($sourcePath, $kind, $directory);
    }
}
