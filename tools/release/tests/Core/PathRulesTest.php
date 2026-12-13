<?php

declare(strict_types=1);

namespace Release\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Release\Core\ArchiveError;
use Release\Core\PathRules;

final class PathRulesTest extends TestCase
{
    public function test_ordinary_relative_paths_are_accepted(): void
    {
        foreach (['artisan', 'public/.htaccess', 'vendor/a-b/c.d/e_f.php', 'lang/fr/é.php', str_repeat('a/', 127).'b'] as $path) {
            $this->assertNull(PathRules::problem($path), $path);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function refused(): iterable
    {
        yield 'empty' => ['', 'empty'];
        yield 'absolute' => ['/etc/passwd', 'absolute'];
        yield 'parent segment' => ['public/../../etc/passwd', '".." segment'];
        yield 'only parent' => ['..', '".." segment'];
        yield 'dot segment' => ['public/./index.php', '"." segment'];
        yield 'empty segment' => ['public//index.php', 'empty segment'];
        yield 'trailing slash' => ['public/', 'empty segment'];
        yield 'backslash' => ['public\\..\\x', 'backslash'];
        yield 'NUL' => ["public/index.php\0.txt", 'control character'];
        yield 'newline' => ["public/a\nb", 'control character'];
        yield 'invalid UTF-8' => ["public/\xff.php", 'UTF-8'];
        yield 'too long' => [str_repeat('a', 256), 'longer than 255'];
    }

    #[DataProvider('refused')]
    public function test_unsafe_paths_are_refused(string $path, string $reason): void
    {
        $this->assertStringContainsString($reason, (string) PathRules::problem($path));

        $this->expectException(ArchiveError::class);
        PathRules::assertSafe($path);
    }

    public function test_parent(): void
    {
        $this->assertSame('', PathRules::parent('artisan'));
        $this->assertSame('public/build', PathRules::parent('public/build/manifest.json'));
    }
}
