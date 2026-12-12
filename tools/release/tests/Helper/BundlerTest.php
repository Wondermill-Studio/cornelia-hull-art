<?php

declare(strict_types=1);

namespace Release\Tests\Helper;

use PHPUnit\Framework\TestCase;
use Release\Helper\Bundler;
use Release\Remote\Main;
use Release\Tests\Support;

final class BundlerTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    public function test_the_helper_is_the_same_byte_for_byte_each_time_and_carries_no_dependency(): void
    {
        $first = (new Bundler(dirname(__DIR__, 2)))->build();
        $second = (new Bundler(dirname(__DIR__, 2)))->build();

        $this->assertSame($first['sha256'], $second['sha256']);
        $this->assertSame(hash('sha256', $first['source']), $first['sha256']);
        $this->assertStringNotContainsString('Symfony\\', $first['source']);
        $this->assertDoesNotMatchRegularExpression('/(require|include)(_once)?\s*[^;]*autoload/', $first['source']);
    }

    public function test_it_runs_only_when_invoked_with_its_own_digest(): void
    {
        $dir = Support::tempDir();
        $file = $dir.'/helper.php';
        $digest = (new Bundler(dirname(__DIR__, 2)))->write($file);
        $this->assertSame('600', decoct(fileperms($file) & 0777));

        [$exit, $out] = self::php($file, $digest, 'version');
        $this->assertSame(0, $exit);
        $this->assertStringStartsWith(Main::RESULT_PREFIX, $out);
        $this->assertTrue(json_decode(substr(trim($out), strlen(Main::RESULT_PREFIX)), true)['sodium']);

        [$exit, $out, $err] = self::php($file, str_repeat('0', 64), 'version');
        $this->assertSame(Bundler::REFUSED_EXIT, $exit);
        $this->assertSame('', $out);
        $this->assertStringContainsString('refusing to run', $err);

        // A copy cut short in transit, run with the digest that was sent.
        file_put_contents($dir.'/cut.php', substr((string) file_get_contents($file), 0, -200));
        [$exit, $out] = self::php($dir.'/cut.php', $digest, 'version');
        $this->assertNotSame(0, $exit);
        $this->assertStringNotContainsString(Main::RESULT_PREFIX, $out);

        // A copy changed in transit, by one byte where it would still parse.
        $changed = str_replace('Generated: do not edit.', 'Generated: do not edit!', (string) file_get_contents($file));
        file_put_contents($dir.'/changed.php', $changed);
        [$exit] = self::php($dir.'/changed.php', $digest, 'version');
        $this->assertSame(Bundler::REFUSED_EXIT, $exit);
    }

    /** @return array{int, string, string} */
    private static function php(string $file, string ...$args): array
    {
        $process = proc_open([PHP_BINARY, $file, ...array_values($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
