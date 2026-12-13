<?php

namespace Tests\Feature\Studio;

use App\Models\User;
use Database\Seeders\BrowserTestingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The browser-test fixtures include accounts with a known password, so the
 * seeder must refuse to run anywhere but the isolated browser-testing
 * instance.
 */
class BrowserTestingSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_refuses_to_run_outside_the_browser_testing_instance(): void
    {
        foreach (['testing', 'local', 'production'] as $environment) {
            $this->app->detectEnvironment(fn () => $environment);

            try {
                // Called directly: db:seed would also stop to ask in production.
                app(BrowserTestingSeeder::class)->run();
                $this->fail("The browser-test fixtures were seeded in [{$environment}].");
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('browser-testing instance', $exception->getMessage());
            }
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_its_accounts_file_names_one_person_per_role_and_a_disabled_one(): void
    {
        $fixtures = json_decode((string) file_get_contents(base_path(BrowserTestingSeeder::ACCOUNTS_FILE)), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($fixtures);
        $this->assertSame(['owner', 'administrator', 'editor', 'disabled'], array_keys($fixtures['accounts']));
        $this->assertTrue($fixtures['accounts']['disabled']['disabled']);

        foreach ($fixtures['accounts'] as $account) {
            $this->assertStringEndsWith('.test', $account['email'], 'Fixture addresses use the reserved .test domain.');
        }
    }
}
