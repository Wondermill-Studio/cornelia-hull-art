<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Artwork;
use App\Models\Page;
use App\Models\User;
use App\Support\StudioRoles;
use App\Testing\BrowserTestingInstance;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use JsonException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use RuntimeException;

/**
 * Fixtures of the isolated browser-testing instance, and nowhere else: one
 * person per studio role and a disabled one, all with the known test-only
 * password and authenticator-app key (two-factor is required, D-065), and a
 * few sample pieces and a page with made-up titles.
 *
 * The accounts are listed once, in tests/Browser/fixtures/accounts.json,
 * which the Playwright helper (tests/Browser/auth.ts) reads too.
 *
 * Refuses to run unless the application is that instance (APP_ENV=e2e) and
 * its databases and storage are its own, so no account with a known password
 * can be created in development, the PHP tests or production. Run by
 * `php artisan e2e:reset` (ResetBrowserTestingInstance::SEEDERS) after the
 * DatabaseSeeder.
 */
class BrowserTestingSeeder extends Seeder
{
    public const ACCOUNTS_FILE = 'tests/Browser/fixtures/accounts.json';

    public function run(): void
    {
        self::assertBrowserTestingInstance();

        $this->seedAccounts();
        $this->seedArtwork();
        $this->seedPages();
    }

    /**
     * @throws RuntimeException outside the browser-testing instance
     */
    public static function assertBrowserTestingInstance(): void
    {
        if (! BrowserTestingInstance::active()) {
            throw new RuntimeException('The browser-test fixtures are only seeded in the browser-testing instance (APP_ENV='.BrowserTestingInstance::ENVIRONMENT.').');
        }

        BrowserTestingInstance::assertIsolated();
    }

    private function seedAccounts(): void
    {
        StudioRoles::ensure();

        $fixtures = $this->accounts();
        $password = Hash::make($fixtures['password']);

        foreach ($fixtures['accounts'] as $account) {
            $user = new User;
            $user->forceFill([
                'name' => $account['name'],
                'email' => $account['email'],
                'password' => $password,
                'email_verified_at' => now(),
                'disabled_at' => ($account['disabled'] ?? false) ? now() : null,
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($account['totpSecret']),
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(
                    Collection::times(8, fn () => RecoveryCode::generate())->all(),
                )),
                'two_factor_confirmed_at' => now(),
            ])->save();

            $user->syncRoles([UserRole::from($account['role'])->value]);
        }
    }

    /**
     * Drafts (one without a title), pieces on the site and a hidden one, with
     * different "last changed" times so Home's list has an order to show.
     */
    private function seedArtwork(): void
    {
        $pieces = [
            ['title' => 'Sample blue stone', 'state' => 'draft', 'changed' => now()->subMinutes(20)],
            ['title' => '', 'state' => 'draft', 'changed' => now()->subHours(5)],
            ['title' => 'Sample two herons', 'state' => 'draft', 'changed' => now()->subDays(3)],
            ['title' => 'Sample harbour at dusk', 'state' => 'published', 'changed' => now()->subDays(10)],
            ['title' => 'Sample three pebbles', 'state' => 'published', 'changed' => now()->subDays(12)],
            ['title' => 'Sample old fox', 'state' => 'archived', 'changed' => now()->subDays(40)],
        ];

        foreach ($pieces as $piece) {
            $artwork = Artwork::query()->create(['title' => $piece['title']]);

            match ($piece['state']) {
                'published' => $artwork->publish($piece['changed']),
                'archived' => $artwork->publish($piece['changed'])->archive(),
                default => null,
            };

            Artwork::query()->whereKey($artwork->id)->update(['updated_at' => $piece['changed']]);
        }
    }

    /**
     * The DatabaseSeeder has made About and Contact as drafts; add one page
     * that is on the site.
     */
    private function seedPages(): void
    {
        Page::query()->create(['title' => 'Sample workshops page'])->publish();
    }

    /**
     * @return array{password: string, accounts: array<string, array{name: string, email: string, role: string, totpSecret: string, disabled?: bool}>}
     */
    private function accounts(): array
    {
        $path = base_path(self::ACCOUNTS_FILE);

        try {
            /** @var array{password: string, accounts: array<string, array{name: string, email: string, role: string, totpSecret: string, disabled?: bool}>} $fixtures */
            $fixtures = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Could not read {$path}: {$exception->getMessage()}", previous: $exception);
        }

        return $fixtures;
    }
}
