<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Operation\LockHeld;
use Release\Version;
use Throwable;

/**
 * The host-side helper's entry: `php helper.php <its sha256> <command>
 * <base64 JSON>`. The digest has been checked before this runs (the
 * bundle's first lines). Progress goes to standard error as it happens;
 * the result is one line on standard output, after RESULT_PREFIX, as JSON.
 * Exit 0 when the command did what was asked, 1 when it refused or
 * failed, 2 when the call itself was malformed.
 */
final class Main
{
    public const string RESULT_PREFIX = '@@release-result ';

    /** @param list<string> $args */
    public static function run(array $args): int
    {
        $say = static function (string $line): void {
            fwrite(STDERR, $line."\n");
        };

        $command = $args[0] ?? '';
        $decoded = base64_decode($args[1] ?? 'e30=', true);
        $params = is_string($decoded) ? json_decode($decoded, true) : null;

        if (! is_array($params)) {
            return self::answer(2, ['ok' => false, 'error' => 'The call\'s parameters are not readable.']);
        }

        try {
            $result = match ($command) {
                'version' => ['tool' => Version::TOOL, 'php' => PHP_VERSION, 'sodium' => extension_loaded('sodium'), 'proc_open' => function_exists('proc_open')],
                'status' => Status::read(Target::from($params)),
                'manifest' => ['manifest' => json_decode(Target::from($params)->manifest(self::text($params, 'release'))->toJson(), true)],
                'digest' => ['sha256' => self::digest(Target::from($params), self::text($params, 'name'))],
                'install' => Install::run(Target::from($params), $params, $say),
                'deploy' => Deploy::run(Target::from($params), $params, $say),
                'rollback' => Rollback::run(Target::from($params), $params, $say),
                'preflight' => self::preflight(Target::from($params), $params),
                'settings' => Settings::run(Target::from($params), $params, $say),
                'recover' => Recover::run(Target::from($params), $params, $say),
                'resolve' => Resolve::run(Target::from($params), $params, $say),
                'backup' => Backup::run(Target::from($params), $params, $say),
                'discard' => self::discard(Target::from($params), self::text($params, 'name')),
                default => throw new Refused('Not a helper command: '.$command),
            };
        } catch (Refused|LockHeld $refused) {
            return self::answer(1, ['ok' => false, 'refused' => true, 'error' => $refused->getMessage()]);
        } catch (Throwable $error) {
            return self::answer(1, ['ok' => false, 'refused' => false, 'error' => $error->getMessage()]);
        }

        return self::answer(0, ['ok' => true] + $result);
    }

    /** @param array<string, mixed> $result */
    private static function answer(int $exit, array $result): int
    {
        fwrite(STDOUT, self::RESULT_PREFIX.json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n");

        return $exit;
    }

    /** @param array<mixed> $params */
    private static function text(array $params, string $key): string
    {
        if (! is_string($params[$key] ?? null)) {
            throw new Refused('The call needs '.$key.'.');
        }

        return $params[$key];
    }

    private static function digest(Target $target, string $name): string
    {
        $file = $target->incoming($name);

        if (! is_file($file)) {
            throw new Refused($name.' was not received.');
        }

        return (string) hash_file('sha256', $file);
    }

    /**
     * The installation's preflight, changing nothing: the settings come on
     * standard input, so that nothing but the helper is written on the
     * target and no value is on a command line.
     *
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private static function preflight(Target $target, array $params): array
    {
        $settings = null;

        if (($params['settings_on_stdin'] ?? false) === true) {
            $text = stream_get_contents(STDIN);
            $settings = is_string($text) && trim($text) !== '' ? Env::parse($text) : null;
        }

        $extensions = array_values(array_filter(is_array($params['extensions'] ?? null) ? $params['extensions'] : [], 'is_string'));
        $report = Preflight::inspect($target, $settings, $extensions);

        return [
            'summary' => $report['refusals'] === []
                ? 'Nothing would stop an installation'.($report['findings'] === [] ? '.' : '; see the findings.')
                : count($report['refusals']).' thing(s) would stop an installation.',
            'ready' => $report['refusals'] === [],
            'retry' => $report['retry'],
        ] + $report;
    }

    /** @return array<string, mixed> */
    private static function discard(Target $target, string $name): array
    {
        $file = $target->incoming($name);
        @unlink($file);

        return ['discarded' => ! file_exists($file)];
    }
}
