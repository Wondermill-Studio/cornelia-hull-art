<?php

declare(strict_types=1);

namespace Release\Host;

use RuntimeException;

/**
 * The two files installed once on a target, from host/: the front
 * controller (the website folder's index.php) and the cron wrapper, with
 * the target's folders and its PHP written in.
 */
final class Templates
{
    /**
     * The templates' sources, filled in by the host-side helper, which
     * carries them in its one file (src/Helper/Bundler.php); otherwise
     * they are read from host/.
     *
     * @var array<string, string>
     */
    public static array $embedded = [];

    public static function frontController(Layout $layout): string
    {
        return self::fill('front-controller.php', ['__TARGET_ROOT__' => $layout->root]);
    }

    public static function cron(Layout $layout, Php $php): string
    {
        return self::fill('cron.php', ['__TARGET_ROOT__' => $layout->root, '__PHP__' => $php->binary]);
    }

    /** @param array<string, string> $values */
    private static function fill(string $file, array $values): string
    {
        $template = self::$embedded[$file] ?? @file_get_contents(dirname(__DIR__, 2).'/host/'.$file);

        if ($template === false) {
            throw new RuntimeException('Missing template host/'.$file);
        }

        foreach ($values as $placeholder => $value) {
            if (preg_match('#^/[A-Za-z0-9._/-]+$#', $value) !== 1) {
                throw new RuntimeException('Not a plain absolute path: '.$value);
            }

            $quoted = "'".$placeholder."'";

            if (substr_count($template, $quoted) !== 1) {
                throw new RuntimeException('host/'.$file.' should name '.$placeholder.' once.');
            }

            $template = str_replace($quoted, var_export($value, true), $template);
        }

        return $template;
    }
}
