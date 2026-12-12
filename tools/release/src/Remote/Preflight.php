<?php

declare(strict_types=1);

namespace Release\Remote;

use Release\Host\Activator;
use Release\Operation\Journal;
use RuntimeException;
use Throwable;

/**
 * What an installation would find, read without changing anything: the
 * refusals (each one stops `install`), findings for the owner that do not
 * stop it, and the facts behind both. `install --check` reports it;
 * `install` applies the same refusals, before it makes anything and again
 * once it holds the lock.
 *
 * A private folder counts as empty when it is absent, holds only
 * incoming/, or holds what a first installation left when it stopped
 * before migrating (its journal names nothing but installations that
 * never began to migrate): that installation may simply be run again.
 * Anything further along is reset by hand (tools/release/README.md).
 */
final class Preflight
{
    /** What the helper itself needs of PHP on the command line. */
    public const array HELPER_EXTENSIONS = ['json', 'mbstring', 'pdo_mysql', 'sodium', 'zlib'];

    /** Below this much free space an installation is told so (a release and its unpacked copy, and the first backups). */
    private const int LOW_DISK_BYTES = 1_000_000_000;

    /**
     * @param  array<string, string>|null  $settings  the settings to install with, if sent
     * @param  list<string>  $extensions  the extensions the release's manifest requires (ext-…)
     * @return array{refusals: list<string>, findings: list<string>, facts: array<string, mixed>, retry: bool}
     */
    public static function inspect(Target $target, ?array $settings, array $extensions = []): array
    {
        $refusals = [];
        $findings = [];
        $facts = ['target' => $target->name, 'root' => $target->layout->root, 'public' => $target->layout->public];

        $retry = self::privateFolder($target, $refusals, $facts);
        self::websiteFolder($target, $refusals, $findings, $facts);
        self::settings($target, $settings, $refusals, $facts);
        self::php($extensions, $refusals, $facts);

        $client = Database::dumpClient();
        $facts['dump_client'] = $client;

        if ($client['problem'] !== null) {
            $findings[] = 'Dump client: '.$client['problem'];
        }

        $free = @disk_free_space(self::existing($target->layout->root));
        $facts['disk_free_bytes'] = $free === false ? null : (int) $free;

        if ($free === false) {
            $findings[] = 'The free disk space could not be read.';
        } elseif ($free < self::LOW_DISK_BYTES) {
            $findings[] = sprintf('Only %.0f MB free on the disk of the private folder.', $free / 1e6);
        }

        return ['refusals' => $refusals, 'findings' => $findings, 'facts' => $facts, 'retry' => $retry];
    }

    /**
     * @param  list<string>  $refusals
     * @param  array<string, mixed>  $facts
     * @return bool whether a first installation that stopped before migrating is being run again
     */
    private static function privateFolder(Target $target, array &$refusals, array &$facts): bool
    {
        $root = $target->layout->root;

        if (! is_dir($root)) {
            $facts['private_folder'] = ['exists' => false];

            return false;
        }

        $entries = array_values(array_diff(scandir($root) ?: [], ['.', '..']));
        $facts['private_folder'] = ['exists' => true, 'entries' => array_slice($entries, 0, 20)];

        if (array_diff($entries, ['incoming']) === []) {
            return false;
        }

        try {
            $records = (new Journal($target->layout->journal()))->read();
        } catch (RuntimeException $error) {
            $refusals[] = 'The private folder is not empty and its journal cannot be read ('.$error->getMessage().').';

            return false;
        }

        $operations = array_values(array_unique(array_column($records['records'], 'operation')));
        $steps = array_values(array_unique(array_column($records['records'], 'step')));
        $installsOnly = $operations !== [] && ! $records['torn']
            && array_filter($operations, fn (string $operation) => ! str_starts_with($operation, 'install at ')) === [];
        $stoppedBeforeMigrating = $installsOnly && array_intersect($steps, ['migrate', 'activate', 'check', 'reopen']) === [];

        if ($stoppedBeforeMigrating && array_diff($entries, ['incoming', 'shared', 'releases']) === []) {
            $facts['private_folder']['earlier_installation'] = 'stopped before migrating: it is run again';

            return true;
        }

        $shared = is_dir($root.'/shared') ? array_values(array_diff(scandir($root.'/shared') ?: [], ['.', '..'])) : [];

        if ($records['records'] === [] && ! $records['torn'] && array_diff($entries, ['incoming', 'shared']) === [] && array_diff($shared, ['locks', 'journal']) === []) {
            // An installation that stopped right after taking the lock.
            return true;
        }

        $refusals[] = 'The private folder is not empty: '.implode(', ', array_slice($entries, 0, 10)).'.'
            .($installsOnly ? ' A first installation went as far as migrating and stopped: it is reset by hand before installing again (tools/release/README.md, "A first installation that stopped").' : '');

        return false;
    }

    /**
     * @param  list<string>  $refusals
     * @param  list<string>  $findings
     * @param  array<string, mixed>  $facts
     */
    private static function websiteFolder(Target $target, array &$refusals, array &$findings, array &$facts): void
    {
        $public = $target->layout->public;

        if (! is_dir($public)) {
            $refusals[] = 'The website folder does not exist (the host makes it): '.$public;
            $facts['website_folder'] = ['exists' => false];

            return;
        }

        $entries = array_values(array_diff(scandir($public) ?: [], ['.', '..']));
        $facts['website_folder'] = ['exists' => true, 'entries' => array_slice($entries, 0, 30)];

        foreach (['index.php', 'storage', 'build'] as $name) {
            if (file_exists($public.'/'.$name) || is_link($public.'/'.$name)) {
                $refusals[] = 'The website folder already holds '.$name.'.';
            }
        }

        $file = $public.'/.htaccess';
        $text = is_file($file) ? (string) file_get_contents($file) : null;
        $at = $text === null ? false : strpos($text, Activator::RULES_MARKER);
        $own = $text === null ? '' : ($at === false ? $text : substr($text, 0, $at));
        $auth = self::directives($own, 'AuthType');
        $userFile = self::directives($own, 'AuthUserFile');
        $require = array_filter(self::directives($own, 'Require'), fn (string $value) => preg_match('/^(valid-user|user\s)/i', $value) === 1);

        $facts['htaccess'] = [
            'exists' => $text !== null,
            'marker' => $at !== false,
            'auth_type' => $auth[0] ?? null,
            'auth_user_file' => $userFile[0] ?? null,
            'auth_user_file_readable' => isset($userFile[0]) ? is_readable(trim($userFile[0], '"')) : null,
            'require_user' => $require !== [],
        ];

        if ($at !== false) {
            try {
                (new Activator($target->layout, $target->php))->assertRulesKept();
            } catch (RuntimeException $error) {
                $refusals[] = $error->getMessage();
            }
        }

        if ($auth === [] || $require === []) {
            $message = 'The website folder\'s .htaccess has no password protection (AuthType and Require valid-user) above the release marker.';

            // Staging is private: the application is never to be reachable without the password.
            if ($target->name === 'staging') {
                $refusals[] = $message.' Staging is installed only behind it: set up hPanel\'s password protection for the folder first.';
            } else {
                $findings[] = $message;
            }
        }

        if (isset($userFile[0]) && str_starts_with(trim($userFile[0], '"').'/', $public.'/')) {
            $findings[] = 'The password file (AuthUserFile) is inside the website folder; keep it outside, as hPanel does.';
        }
    }

    /**
     * @param  array<string, string>|null  $settings
     * @param  list<string>  $refusals
     * @param  array<string, mixed>  $facts
     */
    private static function settings(Target $target, ?array $settings, array &$refusals, array &$facts): void
    {
        if ($settings === null) {
            $refusals[] = 'The settings were not received.';
            $facts['database'] = null;

            return;
        }

        if (($settings['SITE_TARGET'] ?? null) !== $target->name) {
            $refusals[] = sprintf('The settings say SITE_TARGET=%s, not %s.', var_export($settings['SITE_TARGET'] ?? null, true), $target->name);
        }

        if (($settings['APP_KEY'] ?? '') === '') {
            $refusals[] = 'The settings have no APP_KEY.';
        }

        if (($url = $target->urlProblem($settings)) !== null) {
            $refusals[] = $url;
        }

        $facts['settings'] = ['names' => count($settings), 'site_target' => $settings['SITE_TARGET'] ?? null, 'app_url_host' => parse_url($settings['APP_URL'] ?? '', PHP_URL_HOST) ?: null];

        try {
            $database = new Database($settings);
            $tables = $database->tables();
            $facts['database'] = ['reachable' => true, 'server' => $database->serverVersion(), 'tables' => count($tables)];

            if ($tables !== []) {
                $refusals[] = 'The database is not empty ('.count($tables).' tables).';
            }
        } catch (Throwable $error) {
            $facts['database'] = ['reachable' => false, 'error' => $error->getMessage()];
            $refusals[] = 'The database cannot be reached: '.$error->getMessage();
        }
    }

    /**
     * @param  list<string>  $extensions
     * @param  list<string>  $refusals
     * @param  array<string, mixed>  $facts
     */
    private static function php(array $extensions, array &$refusals, array &$facts): void
    {
        $wanted = array_values(array_unique([...self::HELPER_EXTENSIONS, ...array_map(fn (string $e) => strtolower((string) preg_replace('/^ext-/', '', $e)), $extensions)]));
        $missing = array_values(array_filter($wanted, fn (string $e) => ! extension_loaded($e)));
        $disabled = array_values(array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions')))));
        $facts['php'] = [
            'version' => PHP_VERSION,
            'binary' => PHP_BINARY,
            'extensions_checked' => $wanted,
            'missing_extensions' => $missing,
            'proc_open' => function_exists('proc_open') && ! in_array('proc_open', $disabled, true),
            'disabled_functions' => $disabled,
            'memory_limit' => ini_get('memory_limit'),
        ];

        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            $refusals[] = 'PHP is '.PHP_VERSION.'; the site needs 8.4.';
        }

        if ($missing !== []) {
            $refusals[] = 'PHP on the command line lacks: '.implode(', ', $missing).'.';
        }

        if (! $facts['php']['proc_open']) {
            $refusals[] = 'proc_open is disabled: the tool runs artisan through it.';
        }
    }

    /** @return list<string> the values of a directive's uncommented lines */
    private static function directives(string $text, string $name): array
    {
        preg_match_all('/^[ \t]*'.$name.'[ \t]+(.+?)[ \t]*$/mi', $text, $matches);

        return $matches[1];
    }

    private static function existing(string $path): string
    {
        while (! is_dir($path) && $path !== '/' && $path !== '') {
            $path = dirname($path);
        }

        return $path === '' ? '/' : $path;
    }
}
