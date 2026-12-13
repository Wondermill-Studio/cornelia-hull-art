<?php

namespace Tests\Feature\Settings;

use App\Actions\Account\EmailChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\TwoFactorCodes;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase, TwoFactorCodes;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('studio/account/profile'));
    }

    public function test_the_name_can_be_changed_and_an_email_sent_with_it_changes_nothing()
    {
        $user = User::factory()->editor()->create(['email' => 'before@example.com']);

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        // The address is changed only from its own screen, after fresh
        // authentication and a link to the new address (EmailChangeTest).
        $this->assertSame('Test User', $user->name);
        $this->assertSame('before@example.com', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->pending_email);
    }

    /**
     * Security review B2: a name is saved on one line, as invitees' names
     * are (PersonName), since it goes into emails.
     */
    public function test_the_name_is_saved_on_one_line(): void
    {
        $user = User::factory()->editor()->create();

        $this->actingAs($user)
            ->patch(route('profile.update'), ['name' => "  Cornelia\n===\u{2028}<b>Hull</b>\u{200B}\t "])
            ->assertSessionHasNoErrors();
        $this->assertSame('Cornelia === <b>Hull</b>', $user->fresh()?->name);

        // Nothing but white space and invisible characters is no name.
        $this->actingAs($user)
            ->patch(route('profile.update'), ['name' => "\n\u{2029}\u{202E}\t"])
            ->assertSessionHasErrors('name');
        $this->assertSame('Cornelia === <b>Hull</b>', $user->fresh()?->name);
    }

    public function test_email_is_stored_in_lowercase_so_the_user_can_still_log_in()
    {
        $user = User::factory()->editor()->create();

        $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('account-email.store'), ['email' => 'Test@Example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('test@example.com', $user->refresh()->pending_email);

        $this->get(URL::temporarySignedRoute('email-change.confirm', now()->addHour(), [
            'id' => $user->id,
            'hash' => EmailChange::hash('test@example.com'),
        ]))->assertRedirect(route('profile.edit'));

        $this->assertSame('test@example.com', $user->refresh()->email);

        $this->post(route('logout'));

        $this->post(route('login.store'), [
            'email' => 'Test@Example.com',
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->post(route('two-factor.login.store'), ['code' => $this->codeFor($user)]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_email_must_be_unique_regardless_of_case()
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $user = User::factory()->editor()->create();

        $response = $this
            ->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('account-email.show'))
            ->post(route('account-email.store'), [
                'email' => 'Taken@Example.com',
            ]);

        $response
            ->assertSessionHasErrors('email')
            ->assertRedirect(route('account-email.show'));

        $this->assertNull($user->refresh()->pending_email);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->editor()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_an_account_cannot_be_deleted_through_the_studio()
    {
        // Nothing is deleted for good through the studio (D-064), and the
        // last owner cannot be removed (D-063): the starter kit's "delete
        // account" is gone.
        $user = User::factory()->owner()->create();

        $this->actingAs($user)
            ->delete('/studio/account/profile', ['password' => 'password'])
            ->assertMethodNotAllowed();

        $this->assertNotNull($user->fresh());
        $this->assertAuthenticatedAs($user);
    }
}
