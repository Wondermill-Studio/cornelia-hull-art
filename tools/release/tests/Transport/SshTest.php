<?php

declare(strict_types=1);

namespace Release\Tests\Transport;

use PHPUnit\Framework\TestCase;
use Release\Tests\Support;
use Release\Transport\Ssh;
use RuntimeException;

final class SshTest extends TestCase
{
    protected function tearDown(): void
    {
        Support::cleanUp();
    }

    public function test_it_refuses_to_connect_without_a_pinned_host_key(): void
    {
        $file = Support::tempDir().'/known_hosts';
        file_put_contents($file, "# No key yet: add the host's key, verified with the owner.\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No host key is pinned');

        new Ssh('example.test', 65002, 'u1', $file);
    }

    public function test_a_target_file_and_its_pinned_key_can_never_be_committed(): void
    {
        $targets = dirname(__DIR__, 2).'/targets';
        $rules = array_values(array_filter(array_map('trim', file($targets.'/.gitignore') ?: []), fn (string $line) => $line !== '' && $line[0] !== '#'));

        $this->assertSame(['*', '!.gitignore', '!*.example.*', '!rehearsal.json'], $rules, 'Everything is ignored but the examples and the rehearsal\'s own target.');

        $example = json_decode((string) file_get_contents($targets.'/staging.example.json'), true);
        $this->assertIsArray($example);
        $this->assertSame('tools/release/targets/staging.known_hosts', $example['ssh']['known_hosts']);
        $this->assertArrayNotHasKey('identity', $example['ssh'], 'The operator\'s SSH agent holds the key.');
    }

    public function test_it_checks_the_host_key_strictly_and_quotes_every_argument(): void
    {
        $file = Support::tempDir().'/known_hosts';
        file_put_contents($file, "|1|abc=|def= ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIExample\n");
        $ssh = new Ssh('example.test', 65002, 'u1', $file);

        $command = $ssh->command(['/opt/alt/php84/usr/bin/php', "it's; rm -rf ~", '$HOME', '']);

        $this->assertContains('StrictHostKeyChecking=yes', $command);
        $this->assertContains('UserKnownHostsFile='.$file, $command);
        $this->assertContains('BatchMode=yes', $command);
        $this->assertSame('u1@example.test', $command[count($command) - 3]);
        $this->assertSame("/opt/alt/php84/usr/bin/php 'it'\\''s; rm -rf ~' '\$HOME' ''", end($command));
    }

    public function test_a_host_or_user_that_could_be_read_as_an_option_is_refused(): void
    {
        $file = Support::tempDir().'/known_hosts';
        file_put_contents($file, "host ssh-ed25519 AAAA\n");

        $this->expectException(RuntimeException::class);

        new Ssh('-oProxyCommand=x', 22, 'u1', $file);
    }
}
