<?php

namespace Tests\Feature\Access;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLogEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Tests\TestCase;

class CreateOwnerCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_asks_for_everything_and_creates_a_verified_owner(): void
    {
        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Ada Owner')
            ->expectsQuestion('Email address', ' Ada@Example.com ')
            ->expectsQuestion('Password', 'a-long-password')
            ->expectsQuestion('Password again', 'a-long-password')
            ->expectsOutputToContain('Owner ada@example.com created.')
            ->assertSuccessful();

        $user = User::query()->sole();
        $this->assertSame('Ada Owner', $user->name);
        $this->assertSame('ada@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('a-long-password', $user->password));
        $this->assertSame(UserRole::Owner, $user->studioRole());
        $this->assertFalse($user->isDisabled());

        $entry = ActivityLogEntry::query()->sole();
        $this->assertSame(ActivityAction::Created, $entry->action);
        $this->assertNull($entry->user_id);
        $this->assertStringNotContainsString('a-long-password', $entry->summary);
    }

    public function test_the_new_owner_can_sign_in_and_use_the_studio(): void
    {
        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Ada Owner')
            ->expectsQuestion('Email address', 'ada@example.com')
            ->expectsQuestion('Password', 'a-long-password')
            ->expectsQuestion('Password again', 'a-long-password')
            ->assertSuccessful();

        $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => 'a-long-password']);

        // Signed in, and held on the set-up screen until she has a second
        // factor (D-065)...
        $this->get(route('studio.site-settings'))->assertRedirect(route('studio.secure-account'));
        $this->get(route('studio.secure-account'))->assertOk();

        // ...which she sets up with Fortify's routes, just signed in, so with
        // no second "confirm your password".
        $this->postJson(route('two-factor.enable'))->assertOk();
        $owner = User::query()->sole();
        $code = (new Google2FA)->getCurrentOtp((string) Fortify::currentEncrypter()->decrypt((string) $owner->two_factor_secret));
        $this->postJson(route('two-factor.confirm'), ['code' => $code])->assertOk();

        // Then the studio is hers, People included.
        $this->get(route('studio.site-settings'))->assertOk();
        $this->get(route('studio.people'))->assertOk();
    }

    public function test_it_refuses_to_run_without_a_terminal(): void
    {
        $this->artisan('studio:create-owner', ['--no-interaction' => true])
            ->expectsOutputToContain('only runs interactively')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_it_takes_no_password_on_the_command_line(): void
    {
        $this->expectException(InvalidOptionException::class);

        $this->artisan('studio:create-owner', ['--password' => 'a-long-password']);
    }

    public function test_passwords_that_do_not_match_create_nobody(): void
    {
        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Ada Owner')
            ->expectsQuestion('Email address', 'ada@example.com')
            ->expectsQuestion('Password', 'a-long-password')
            ->expectsQuestion('Password again', 'a-different-password')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_it_applies_the_applications_password_rules(): void
    {
        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Ada Owner')
            ->expectsQuestion('Email address', 'ada@example.com')
            ->expectsQuestion('Password', 'short')
            ->expectsQuestion('Password again', 'short')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_it_refuses_an_address_already_in_use(): void
    {
        User::factory()->editor()->create(['email' => 'ada@example.com']);

        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Ada Owner')
            ->expectsQuestion('Email address', 'ADA@example.com')
            ->expectsQuestion('Password', 'a-long-password')
            ->expectsQuestion('Password again', 'a-long-password')
            ->assertFailed();

        $this->assertSame(UserRole::Editor, User::query()->sole()->studioRole());
    }

    public function test_it_asks_before_adding_a_second_owner(): void
    {
        User::factory()->owner()->create();

        $this->artisan('studio:create-owner')
            ->expectsConfirmation('There is already an owner. Create another owner?', 'no')
            ->assertFailed();

        $this->assertSame(1, User::query()->count());
    }
}
