<?php

namespace Tests\Feature\People;

use App\Actions\People\AcceptInvitation;
use App\Actions\People\CancelInvitation;
use App\Actions\People\ChangeRole;
use App\Actions\People\DisablePerson;
use App\Actions\People\InvitationCannotBeUsed;
use App\Actions\People\Invitations;
use App\Actions\People\InvitePerson;
use App\Actions\People\ResendInvitation;
use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Models\ActivityLogEntry;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Security\LinkToken;
use App\Security\OpenedLink;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReadsStoredSessions;
use Tests\TestCase;

/**
 * Invitations (plan section 9, "Accounts"; work package 11): sending, the
 * link, accepting, and every way an invitation must fail.
 */
class InvitationsTest extends TestCase
{
    use ReadsStoredSessions;
    use RefreshDatabase;

    private const PASSWORD = 'a-new-long-password';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    // Sending.

    public function test_an_owner_invites_and_only_the_hash_of_the_link_is_kept(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Olive Owner']);

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.store'), ['name' => ' Ada  Lovelace ', 'email' => ' Ada@Example.com ', 'role' => 'editor'])
            ->assertSessionHasNoErrors();

        $invitation = Invitation::query()->sole();
        $this->assertSame('Ada Lovelace', $invitation->name);
        $this->assertSame('ada@example.com', $invitation->email);
        $this->assertSame(UserRole::Editor, $invitation->role);
        $this->assertSame($owner->id, $invitation->invited_by);
        $this->assertEqualsWithDelta(now()->addHours(72)->getTimestamp(), $invitation->expires_at->getTimestamp(), 2);
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count(), 'An account was made before acceptance.');

        $link = $this->linkSentTo('ada@example.com');
        $token = basename($link);
        $this->assertSame(LinkToken::LENGTH, strlen($token));
        $this->assertSame(LinkToken::hash($token), $invitation->token_hash);
        $this->assertStringNotContainsString($token, DB::table('invitations')->get()->toJson());
        $this->assertStringNotContainsString($token, ActivityLogEntry::query()->get()->toJson());

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::PersonInvited)->sole();
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertStringContainsString('ada@example.com', $entry->summary);
    }

    public function test_the_email_names_the_inviter_the_role_and_when_the_link_expires(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'Olive Owner']);
        $invitation = app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Administrator);

        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $notification, array $channels, AnonymousNotifiable $notifiable) use ($invitation): bool {
            $mail = $notification->toMail($notifiable);
            $text = implode(' ', [...$mail->introLines, ...$mail->outroLines]);
            $this->assertSame(['ada@example.com'], array_values((array) $notifiable->routes['mail']));
            $this->assertStringContainsString('Olive Owner', $text);
            $this->assertStringContainsString('an administrator', $text);
            $this->assertStringContainsString($invitation->expires_at->format('j F'), $text);
            $this->assertSame($notification->link, $mail->actionUrl);

            return true;
        });
    }

    public function test_an_administrator_can_invite_editors_but_not_an_administrator_or_an_owner(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        app(InvitePerson::class)($admin, 'Ed', 'ed@example.com', UserRole::Editor);

        foreach (['al@example.com' => UserRole::Administrator, 'os@example.com' => UserRole::Owner] as $email => $role) {
            try {
                app(InvitePerson::class)($admin, 'Someone', $email, $role);
                $this->fail("An administrator invited an {$role->value}.");
            } catch (AuthorizationException) {
                $this->assertSame(0, Invitation::query()->where('email', $email)->count());
            }
        }

        Notification::assertSentOnDemandTimes(InvitationToStudio::class, 1);
    }

    public function test_the_invite_form_answers_an_administrators_owner_or_administrator_invitation_in_words(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        foreach (['owner' => 'Only an owner can invite an owner.', 'administrator' => 'Only an owner can invite an administrator.'] as $role => $words) {
            $this->actingAs($admin)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->post(route('studio.people.invitations.store'), ['name' => 'Os', 'email' => 'os@example.com', 'role' => $role])
                ->assertSessionHasErrors(['role' => $words]);
        }

        $this->assertSame(0, Invitation::query()->count());
        Notification::assertNothingSent();
    }

    public function test_an_editor_cannot_invite(): void
    {
        User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        $this->actingAs($editor)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.store'), ['name' => 'Ed', 'email' => 'ed@example.com', 'role' => 'editor'])
            ->assertForbidden();

        $this->assertSame(0, Invitation::query()->count());
    }

    public function test_an_address_that_has_an_account_is_refused(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->editor()->create(['email' => 'taken@example.com']);

        $this->expectException(ValidationException::class);

        try {
            app(InvitePerson::class)($owner, 'Taken', 'TAKEN@example.com', UserRole::Editor);
        } finally {
            $this->assertSame(0, Invitation::query()->count());
        }
    }

    public function test_one_live_invitation_per_address_and_an_expired_one_is_replaced(): void
    {
        $owner = User::factory()->owner()->create();
        $first = app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Editor);

        try {
            app(InvitePerson::class)($owner, 'Ada again', 'ADA@example.com', UserRole::Administrator);
            $this->fail('A second live invitation was made for one address.');
        } catch (ValidationException $refused) {
            $this->assertArrayHasKey('email', $refused->errors());
        }

        $this->travel(73)->hours();
        $second = app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Editor);

        $this->assertNotNull($first->fresh()?->cancelled_at);
        $this->assertNull($first->fresh()?->token_hash);
        $this->assertSame([$second->id], Invitation::query()->pending()->pluck('id')->all());
    }

    public function test_addresses_sign_in_would_refuse_are_refused(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.store'), ['name' => 'Ada', 'email' => "ad\u{200B}a@example.com", 'role' => 'editor'])
            ->assertSessionHasErrors('email');

        $this->assertSame(0, Invitation::query()->count());
    }

    // The link.

    public function test_the_link_redirects_at_once_to_an_address_without_the_token(): void
    {
        $link = $this->invite();
        $token = basename($link);

        $this->get($link)
            ->assertStatus(303)
            ->assertRedirect(route('invitation.show'))
            ->assertHeader('Referrer-Policy', 'no-referrer');

        // The session keeps the hash, never the token.
        $this->assertSame(LinkToken::hash($token), session('invitation_link')['hash'] ?? null);
        $this->assertStringNotContainsString($token, (string) json_encode(session()->all()));

        $response = $this->get(route('invitation.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/accept-invitation')
                ->where('invitedName', 'Ada Lovelace')
                ->where('name', config('app.name'))
                ->where('email', 'ada@example.com')
                ->where('role', 'Editor'));
        $this->assertStringNotContainsString($token, (string) $response->getContent());
        $this->assertStringNotContainsString(LinkToken::hash($token), (string) $response->getContent());
    }

    public function test_every_link_that_cannot_be_used_gets_the_same_answer(): void
    {
        $owner = User::factory()->owner()->create();
        $links = [
            'unknown' => route('invitation.open', ['token' => LinkToken::generate()]),
            'garbled' => route('invitation.open', ['token' => 'not-a-token']),
        ];

        $links['expired'] = $this->invite('expired@example.com', inviter: $owner);
        Invitation::query()->where('email', 'expired@example.com')->update(['expires_at' => now()->subMinute()]);

        $links['used'] = $this->invite('used@example.com', inviter: $owner);
        $this->accept($links['used'])->assertRedirect(route('studio.secure-account'));
        $this->post(route('logout'));

        $links['cancelled'] = $this->invite('cancelled@example.com', inviter: $owner);
        app(CancelInvitation::class)($owner, Invitation::query()->where('email', 'cancelled@example.com')->sole());

        $links['sent again'] = $this->invite('resent@example.com', inviter: $owner);
        app(ResendInvitation::class)($owner, Invitation::query()->where('email', 'resent@example.com')->sole());

        $demoted = User::factory()->owner()->create();
        $links['inviter demoted'] = $this->invite('demoted@example.com', UserRole::Owner, $demoted);
        app(ChangeRole::class)($owner, $demoted, UserRole::Administrator);

        $answers = [];

        foreach ($links as $kind => $link) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $open = $this->get($link);
            $page = $this->get(route('invitation.show'))->assertOk()->viewData('page');
            $answers[$kind] = [$open->getStatusCode(), $open->headers->get('Location'), $page['component'], $page['url'], json_encode($page['props']['errors'])];
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)), (string) json_encode($answers, JSON_PRETTY_PRINT));
        $this->assertSame([303, route('invitation.show'), 'auth/link-unusable', '/invitation', '{}'], $answers['unknown']);
    }

    // Accepting.

    public function test_accepting_makes_the_account_signs_her_in_and_takes_her_to_set_up(): void
    {
        config(['session.driver' => 'database']);
        $owner = User::factory()->owner()->create(['name' => 'Olive Owner']);
        $link = $this->invite(inviter: $owner);
        $this->get($link);
        $before = session()->getId();

        $response = $this->post(route('invitation.accept'), [
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'remember' => '1',
        ]);

        $response->assertRedirect(route('studio.secure-account'));
        $user = User::query()->where('email', 'ada@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertSame(UserRole::Editor, $user->studioRole());
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse($user->hasSecondFactor());
        $this->assertTrue(password_verify(self::PASSWORD, $user->password));

        // A new session id: whoever planted the old one has nothing.
        $this->assertNotSame($before, session()->getId());
        // No "remember me".
        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_', $cookie->getName());
        }

        // The invitation is used, and its link is dead.
        $invitation = Invitation::query()->sole();
        $this->assertNotNull($invitation->accepted_at);
        $this->assertSame($user->id, $invitation->user_id);
        $this->assertNull($invitation->token_hash);

        // Straight on to set-up, with no second "confirm your password",
        // and nowhere else.
        $this->get(route('studio.secure-account'))->assertOk();
        $this->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::InvitationAccepted)->sole();
        $this->assertSame($user->id, $entry->user_id);
        $this->assertSame($user->id, $entry->subject_id);
        $this->assertStringContainsString('Olive Owner', $entry->summary);
    }

    public function test_the_request_cannot_choose_the_name_address_or_role(): void
    {
        $link = $this->invite();
        $this->get($link);

        $this->post(route('invitation.accept'), [
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'name' => 'Mallory',
            'email' => 'mallory@example.com',
            'role' => 'owner',
            'roles' => ['owner'],
            'email_verified_at' => null,
            'disabled_at' => null,
            'two_factor_confirmed_at' => now()->toDateTimeString(),
        ])->assertRedirect(route('studio.secure-account'));

        $user = User::query()->latest('id')->firstOrFail();
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertSame('ada@example.com', $user->email);
        $this->assertSame(UserRole::Editor, $user->studioRole());
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertSame(0, User::query()->where('email', 'mallory@example.com')->count());
    }

    public function test_the_password_follows_the_same_rules_as_everywhere(): void
    {
        $this->get($this->invite());

        $this->post(route('invitation.accept'), ['password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password');
        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => 'something-else'])
            ->assertSessionHasErrors('password');

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count());
        $this->assertNotNull(Invitation::query()->sole()->token_hash);
    }

    public function test_a_link_works_once(): void
    {
        $link = $this->invite();
        $this->accept($link)->assertRedirect(route('studio.secure-account'));
        $this->post(route('logout'));

        $this->flushSession();
        $this->accept($link)->assertRedirect(route('invitation.show'));
        $this->get(route('invitation.show'))->assertInertia(fn (Assert $page) => $page->component('auth/link-unusable'));
        $this->assertSame(1, User::query()->where('email', 'ada@example.com')->count());
    }

    public function test_two_browsers_with_the_same_link_make_only_one_account(): void
    {
        $link = $this->invite();
        $this->get($link);
        $opened = session('invitation_link');

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('studio.secure-account'));

        // The other browser had opened the link too.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withSession(['invitation_link' => $opened])
            ->post(route('invitation.accept'), ['password' => 'another-long-password', 'password_confirmation' => 'another-long-password'])
            ->assertRedirect(route('invitation.show'));

        $this->assertGuest();
        $this->assertSame(1, User::query()->where('email', 'ada@example.com')->count());
    }

    public function test_an_expired_link_cannot_be_accepted(): void
    {
        $link = $this->invite();
        $this->get($link);
        $this->travel(72)->hours();
        $this->travel(1)->minutes();

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count());
    }

    public function test_sending_again_kills_the_old_link_and_the_new_one_works(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $old = $this->invite(inviter: $owner);
        $this->travel(80)->hours();

        app(ResendInvitation::class)($admin, Invitation::query()->sole());
        $new = $this->linkSentTo('ada@example.com', last: true);
        $this->assertNotSame($old, $new);

        $invitation = Invitation::query()->sole();
        $this->assertSame($admin->id, $invitation->invited_by, 'Whoever sends it again is its inviter.');
        $this->assertTrue($invitation->expires_at->isFuture());

        $this->accept($old)->assertRedirect(route('invitation.show'));
        $this->flushSession();
        $this->accept($new)->assertRedirect(route('studio.secure-account'));
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::InvitationResent)->count());
    }

    public function test_a_cancelled_invitation_cannot_be_accepted(): void
    {
        $owner = User::factory()->owner()->create();
        $link = $this->invite(inviter: $owner);
        $this->get($link);

        app(CancelInvitation::class)($owner, Invitation::query()->sole());

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::InvitationCancelled)->count());
    }

    /**
     * Security review B1: an invitation accepted meanwhile is neither
     * cancelled nor sent again, and the page is told why in words. One
     * cancelled already is answered as done when cancelled again, and is
     * not sent again.
     */
    public function test_an_accepted_or_cancelled_invitation_is_answered_in_words(): void
    {
        $owner = User::factory()->owner()->create();
        $accepted = Invitation::query()->whereKey(app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Editor)->getKey())->sole();
        $accepted->forceFill(['accepted_at' => now(), 'token_hash' => null])->save();
        $joined = Invitations::alreadyJoined($accepted);
        $this->assertStringContainsString('Ada has already joined the studio', $joined);

        foreach ([CancelInvitation::class, ResendInvitation::class] as $action) {
            try {
                app($action)($owner, $accepted);
                $this->fail("{$action} answered an accepted invitation as done.");
            } catch (ValidationException $refused) {
                $this->assertSame([$joined], $refused->errors()['invitation']);
            }
        }
        $this->assertNull($accepted->fresh()?->cancelled_at);

        $cancelled = app(InvitePerson::class)($owner, 'Bea', 'bea@example.com', UserRole::Editor);
        app(CancelInvitation::class)($owner, $cancelled);
        app(CancelInvitation::class)($owner, $cancelled);
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::InvitationCancelled)->count());

        try {
            app(ResendInvitation::class)($owner, $cancelled);
            $this->fail('A cancelled invitation was sent again.');
        } catch (ValidationException $refused) {
            $this->assertSame(['This invitation was cancelled, so it was not sent again.'], $refused->errors()['invitation']);
        }
        Notification::assertSentOnDemandTimes(InvitationToStudio::class, 2);
    }

    public function test_an_address_taken_meanwhile_kills_the_invitation(): void
    {
        $link = $this->invite();
        $this->get($link);
        User::factory()->editor()->create(['email' => 'ada@example.com', 'name' => 'Someone Else']);

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));

        $this->assertGuest();
        $this->assertSame(['Someone Else'], User::query()->where('email', 'ada@example.com')->pluck('name')->all());
    }

    // The inviter's rights are checked again on acceptance.

    public function test_an_inviter_demoted_since_cannot_bring_in_an_owner(): void
    {
        $owner = User::factory()->owner()->create();
        $inviter = User::factory()->owner()->create();
        $link = $this->invite('new-owner@example.com', UserRole::Owner, $inviter);

        app(ChangeRole::class)($owner, $inviter, UserRole::Administrator);

        $this->accept($link)->assertRedirect(route('invitation.show'));
        $this->assertSame(0, User::query()->where('email', 'new-owner@example.com')->count());
        $this->assertSame(1, User::query()->enabledOwners()->count());
    }

    public function test_an_administrator_demoted_to_editor_since_cannot_bring_anyone_in(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $link = $this->invite('ed@example.com', UserRole::Editor, $admin);

        app(ChangeRole::class)($owner, $admin, UserRole::Editor);

        $this->accept($link)->assertRedirect(route('invitation.show'));
        $this->assertSame(0, User::query()->where('email', 'ed@example.com')->count());
    }

    public function test_an_inviter_disabled_since_cannot_bring_anyone_in(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $link = $this->invite('ed@example.com', UserRole::Editor, $admin);

        app(DisablePerson::class)($owner, $admin);

        $this->accept($link)->assertRedirect(route('invitation.show'));
        $this->assertSame(0, User::query()->where('email', 'ed@example.com')->count());
    }

    public function test_an_inviter_who_is_only_an_administrator_cannot_bring_in_an_administrator(): void
    {
        // Seeded directly: no administrator can send one any more, but one
        // sent before the rule changed (or by an owner since demoted to
        // administrator) may still be waiting. It must be dead.
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $token = LinkToken::generate();
        $invitation = Invitation::factory()->role(UserRole::Administrator)->withToken($token)
            ->create(['email' => 'al@example.com', 'invited_by' => $admin->id]);

        $this->assertFalse(Invitations::canBeAccepted($invitation));
        $this->assertNull(Invitations::acceptable(LinkToken::hash($token)));

        try {
            app(AcceptInvitation::class)(LinkToken::hash($token), self::PASSWORD);
            $this->fail('An invitation to be an administrator from an administrator was accepted.');
        } catch (InvitationCannotBeUsed) {
            // expected
        }

        $this->accept(route('invitation.open', ['token' => $token]))->assertRedirect(route('invitation.show'));
        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'al@example.com')->count());
        $this->assertNull($invitation->fresh()?->accepted_at);

        // The same invitation from an owner works.
        $invitation->forceFill(['invited_by' => $owner->id])->save();
        $this->assertTrue(Invitations::canBeAccepted($invitation->fresh()));
    }

    public function test_an_administrators_invitation_to_be_an_editor_can_be_accepted(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $link = $this->invite('ed@example.com', UserRole::Editor, $admin);

        $this->accept($link)->assertRedirect(route('studio.secure-account'));
        $this->assertSame(UserRole::Editor, User::query()->where('email', 'ed@example.com')->sole()->studioRole());
    }

    public function test_an_administrator_cannot_send_again_or_cancel_an_invitation_to_be_an_owner_or_an_administrator(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $this->invite('new-owner@example.com', UserRole::Owner, $owner);
        $this->invite('new-admin@example.com', UserRole::Administrator, $owner);

        foreach (Invitation::query()->get() as $invitation) {
            $hash = $invitation->token_hash;

            foreach ([ResendInvitation::class, CancelInvitation::class] as $action) {
                try {
                    app($action)($admin, $invitation);
                    $this->fail("An administrator could use {$action} on an invitation to be an {$invitation->role->value}.");
                } catch (AuthorizationException) {
                    // expected
                }
            }

            $this->assertSame($hash, $invitation->fresh()?->token_hash);
            $this->assertNull($invitation->fresh()?->cancelled_at);
            $this->assertSame($owner->id, $invitation->fresh()?->invited_by);
        }

        // Through the screen's routes, in words.
        $adminInvitation = Invitation::query()->where('email', 'new-admin@example.com')->sole();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.resend', $adminInvitation))
            ->assertSessionHasErrors(['invitation' => 'Only an owner can change an invitation to be an administrator.']);
        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('studio.people.invitations.cancel', $adminInvitation))
            ->assertSessionHasErrors(['invitation' => 'Only an owner can change an invitation to be an administrator.']);

        $this->assertNull($adminInvitation->fresh()?->cancelled_at);
        $this->assertSame(0, ActivityLogEntry::query()->whereIn('action', [ActivityAction::InvitationResent, ActivityAction::InvitationCancelled])->count());
    }

    // A pending invitation is not an account.

    public function test_a_pending_invitation_cannot_sign_in_or_reset_a_password(): void
    {
        $this->invite();

        foreach (['', 'password', self::PASSWORD] as $password) {
            $this->post(route('login.store'), ['email' => 'ada@example.com', 'password' => $password])
                ->assertSessionHasErrors();
            $this->assertGuest();
        }

        $this->post(route('password.email'), ['email' => 'ada@example.com'])
            ->assertSessionHas('status', PasswordResetLinkController::ANSWER);
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Notification::assertSentOnDemandTimes(InvitationToStudio::class, 1);
        Notification::assertSentOnDemandTimes(ResetPassword::class, 0);

        // The same request for a real account does send a link, so the
        // above is not silence for another reason.
        $real = User::factory()->editor()->create();
        $this->post(route('password.email'), ['email' => $real->email]);
        Notification::assertSentTo($real, ResetPassword::class);
    }

    // Someone already signed in.

    public function test_a_link_opened_while_someone_is_signed_in_does_nothing(): void
    {
        $owner = User::factory()->owner()->create();
        $link = $this->invite(inviter: $owner);

        $this->actingAs($owner)->get($link)->assertRedirect(route('invitation.show'));
        $this->assertNull(session('invitation_link'));
        $this->get(route('invitation.show'))->assertInertia(fn (Assert $page) => $page
            ->component('auth/link-signed-in')
            ->where('signedInAs', $owner->name)
            ->missing('email'));

        // Even with the link opened before signing in.
        $this->withSession(['invitation_link' => ['hash' => Invitation::query()->sole()->token_hash, 'opened_at' => now()->getTimestamp()]])
            ->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));

        $this->assertAuthenticatedAs($owner);
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count());
    }

    // Sessions: fixation and the hour after opening.

    public function test_a_session_planted_before_the_link_is_opened_cannot_accept_the_invitation(): void
    {
        config(['session.driver' => 'database']);
        $owner = User::factory()->owner()->create();
        $link = $this->invite('ada@example.com', UserRole::Owner, $owner);

        // Someone gets a valid session cookie of their own and plants it in
        // her browser (a sibling subdomain, or a plain-HTTP answer).
        $planted = $this->get(route('login'))->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($planted);
        $this->assertTrue(DB::table('sessions')->where('id', $planted)->exists());

        // She opens her link with it: the session gets a new id, the
        // planted one is destroyed.
        $this->app['session']->driver()->flush();
        $opened = $this->withCookie(config('session.cookie'), $planted)->get($link)->assertRedirect(route('invitation.show'));
        $hers = $opened->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($hers);
        $this->assertNotSame($planted, $hers);
        $this->assertFalse(DB::table('sessions')->where('id', $planted)->exists());

        // Whoever still holds the planted cookie can accept nothing. In the
        // first minute the replaced session is answered "try again"
        // (App\Http\Middleware\StartSession), after it as a session that is
        // simply gone.
        $attempt = fn () => $this->withCookie(config('session.cookie'), $planted)
            ->post(route('invitation.accept'), ['password' => 'attacker-chosen-password', 'password_confirmation' => 'attacker-chosen-password']);

        $this->app['session']->driver()->flush();
        $attempt()->assertStatus(503);
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);
        $this->assertGuest();

        $this->travel(2)->minutes();
        $this->app['session']->driver()->flush();
        $attempt()->assertRedirect(route('invitation.show'));
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.com']);
        $this->assertGuest();

        // She, with hers, can.
        $this->app['session']->driver()->flush();
        $this->withCookie(config('session.cookie'), $hers)
            ->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('studio.secure-account'));
        $this->assertDatabaseHas('users', ['email' => 'ada@example.com']);
    }

    public function test_accepting_gives_the_session_a_new_id(): void
    {
        config(['session.driver' => 'database']);
        $link = $this->invite();

        $opened = $this->get($link)->getCookie(config('session.cookie'))?->getValue();
        $this->assertIsString($opened);
        $this->assertTrue(DB::table('sessions')->where('id', $opened)->exists());

        $this->app['session']->driver()->flush();
        $accepted = $this->withCookie(config('session.cookie'), $opened)
            ->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('studio.secure-account'));
        $signedIn = $accepted->getCookie(config('session.cookie'))?->getValue();

        $this->assertIsString($signedIn);
        $this->assertNotSame($opened, $signedIn);
        $this->assertFalse(DB::table('sessions')->where('id', $opened)->exists(), 'The session that opened the link lives on.');
        $this->assertSame(
            User::query()->where('email', 'ada@example.com')->value('id'),
            DB::table('sessions')->where('id', $signedIn)->value('user_id'),
        );
    }

    public function test_an_opened_link_is_good_for_an_hour_in_that_browser(): void
    {
        $this->get($this->invite());

        $this->travel(OpenedLink::MINUTES + 1)->minutes();

        $this->get(route('invitation.show'))->assertInertia(fn (Assert $page) => $page->component('auth/link-unusable'));
        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));
        $this->assertSame(0, User::query()->where('email', 'ada@example.com')->count());

        // Opened again, it works: the invitation itself is still live.
        $this->flushSession();
        Invitation::query()->update(['expires_at' => now()->addHour()]);
        $this->accept($this->linkSentTo('ada@example.com'))->assertRedirect(route('studio.secure-account'));
    }

    // An expired invitation replaced by a new one.

    public function test_replacing_an_expired_invitation_is_cancelling_it_and_is_logged(): void
    {
        $owner = User::factory()->owner()->create();
        $first = app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Owner);
        $this->travel(73)->hours();

        app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Editor);

        $this->assertNotNull($first->fresh()?->cancelled_at);
        $entry = ActivityLogEntry::query()->where('action', ActivityAction::InvitationCancelled)->sole();
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame($first->id, $entry->subject_id);
        $this->assertStringContainsString('expired, replaced by a new invitation', $entry->summary);
    }

    public function test_an_administrator_cannot_close_an_expired_invitation_to_be_an_owner_by_inviting_the_address(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $ownersInvitation = app(InvitePerson::class)($owner, 'Second Owner', 'second@example.com', UserRole::Owner);
        $ownersInvitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.store'), ['name' => 'Second Owner', 'email' => 'second@example.com', 'role' => 'editor'])
            ->assertSessionHasErrors(['email' => 'This address has an earlier invitation that has expired, and you cannot replace it. Only an owner can change an invitation to be an owner.']);

        $this->assertNull($ownersInvitation->fresh()?->cancelled_at, 'The administrator closed an invitation to be an owner.');
        $this->assertSame(1, Invitation::query()->count());
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::InvitationCancelled)->count());
    }

    public function test_an_administrator_cannot_close_an_expired_invitation_to_be_an_administrator_by_inviting_the_address(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $ownersInvitation = app(InvitePerson::class)($owner, 'Second Admin', 'second@example.com', UserRole::Administrator);
        $ownersInvitation->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('studio.people.invitations.store'), ['name' => 'Second Admin', 'email' => 'second@example.com', 'role' => 'editor'])
            ->assertSessionHasErrors(['email' => 'This address has an earlier invitation that has expired, and you cannot replace it. Only an owner can change an invitation to be an administrator.']);

        $this->assertNull($ownersInvitation->fresh()?->cancelled_at, 'The administrator closed an invitation to be an administrator.');
        $this->assertSame(1, Invitation::query()->count());
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::InvitationCancelled)->count());
    }

    public function test_an_administrator_replaces_an_expired_invitation_to_be_an_editor(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $earlier = app(InvitePerson::class)($owner, 'Ed', 'ed@example.com', UserRole::Editor);
        $earlier->forceFill(['expires_at' => now()->subMinute()])->save();

        app(InvitePerson::class)($admin, 'Ed', 'ed@example.com', UserRole::Editor);

        $this->assertNotNull($earlier->fresh()?->cancelled_at);
        $this->assertSame(1, Invitation::query()->pending()->count());
    }

    // The address taken in the very instant of accepting.

    public function test_an_address_taken_in_the_same_instant_gets_the_link_cannot_be_used_page(): void
    {
        $link = $this->invite();
        $this->get($link);

        // Another account takes the address after the check and before the
        // insert (an email change confirmed at that instant): the unique
        // index refuses the insert.
        $taken = false;
        User::creating(function (User $creating) use (&$taken): void {
            if (! $taken && $creating->email === 'ada@example.com') {
                $taken = true;
                DB::table('users')->insert(['name' => 'Someone Else', 'email' => 'ada@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertRedirect(route('invitation.show'));

        $this->assertTrue($taken);
        $this->assertGuest();
        $this->assertNull(Invitation::query()->sole()->accepted_at);
        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::InvitationAccepted)->count());
    }

    // Limits and secrets.

    public function test_accepting_is_limited_per_network_address(): void
    {
        $this->get($this->invite());

        foreach (range(1, 10) as $try) {
            $this->post(route('invitation.accept'), ['password' => 'short', 'password_confirmation' => 'short'])
                ->assertSessionHasErrors('password');
        }

        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])
            ->assertStatus(429);
        $this->assertGuest();
    }

    public function test_opening_links_is_limited_per_network_address(): void
    {
        foreach (range(1, 60) as $try) {
            $this->get(route('invitation.open', ['token' => LinkToken::generate()]))->assertStatus(303);
        }

        $this->get(route('invitation.open', ['token' => LinkToken::generate()]))->assertStatus(429);
        $this->get(route('set-up.open', ['token' => LinkToken::generate()]))->assertStatus(429);
    }

    public function test_the_token_never_reaches_the_database_the_logs_or_a_page(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });
        $this->storeSessionsInDatabase();

        $owner = User::factory()->owner()->create();
        $link = $this->invite(inviter: $owner);
        $token = basename($link);

        $this->get($link);
        $page = $this->get(route('invitation.show'));
        $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
        $setUp = $this->get(route('studio.secure-account'));

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $people = $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->get(route('studio.people'));

        foreach ([
            'invitations' => DB::table('invitations')->get()->toJson(),
            'activity log' => ActivityLogEntry::query()->get()->toJson(),
            'sessions' => $this->storedSessions(),
            'accept page' => (string) $page->getContent(),
            'set-up page' => (string) $setUp->getContent(),
            'People' => (string) $people->getContent(),
            'logs' => implode("\n", $logged),
        ] as $where => $text) {
            $this->assertStringNotContainsString($token, $text, "The token is in the {$where}.");
        }
    }

    public function test_old_invitations_are_pruned_a_week_after_they_expire(): void
    {
        $kept = Invitation::factory()->expired()->create();
        $old = Invitation::factory()->create(['sent_at' => now()->subDays(11), 'expires_at' => now()->subDays(8)]);
        $live = Invitation::factory()->create();

        $this->artisan('model:prune', ['--model' => [Invitation::class]])->assertSuccessful();

        $this->assertModelExists($kept);
        $this->assertModelExists($live);
        $this->assertModelMissing($old);
    }

    /**
     * Invites someone and returns the emailed link.
     */
    private function invite(string $email = 'ada@example.com', UserRole $role = UserRole::Editor, ?User $inviter = null): string
    {
        $inviter ??= User::factory()->owner()->create();

        app(InvitePerson::class)($inviter, 'Ada Lovelace', $email, $role);

        return $this->linkSentTo($email, last: true);
    }

    private function linkSentTo(string $email, bool $last = false): string
    {
        $links = [];

        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$links): bool {
            if (in_array($email, (array) $notifiable->routes['mail'], true)) {
                $links[] = $notification->link;
            }

            return true;
        });

        $this->assertNotEmpty($links, "No invitation was sent to {$email}.");

        return $last ? (string) end($links) : $links[0];
    }

    /**
     * Opens the link in this session and accepts it.
     */
    private function accept(string $link): TestResponse
    {
        $this->get($link);

        return $this->post(route('invitation.accept'), ['password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD]);
    }
}
