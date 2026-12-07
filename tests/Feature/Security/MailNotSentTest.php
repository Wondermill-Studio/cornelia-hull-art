<?php

namespace Tests\Feature\Security;

use App\Actions\Account\EmailChange;
use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Http\Middleware\ConfirmSubmissions;
use App\Http\Responses\VerificationLinkSent;
use App\Models\Invitation;
use App\Models\SetUpLink;
use App\Models\User;
use App\Security\MailOnlyTo;
use App\Security\SignInLimits;
use App\Support\MailNotSent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Tests\TestCase;

/**
 * What a signed-in person is told when the list of the only addresses the
 * site may write to (App\Security\MailOnlyTo, for a private staging site)
 * withholds an email she asked for: that it was not sent, never "sent"
 * (App\Support\MailNotSent).
 *
 * Each place is tried three ways: without a list, and with a list and a
 * listed address, the answer is exactly what it has always been; with a
 * list and an address not on it, the answer says the email was not sent and
 * none is. The People screen says "sent" itself, in the browser, when the
 * answer carries no words of its own (resources/js/hooks/use-flash-toast.ts,
 * serverSpoke), so there "as before" is an answer with no words.
 *
 * Mail goes through the real mailer into the "array" transport, so what is
 * counted is what would have reached the mail server.
 */
class MailNotSentTest extends TestCase
{
    use RefreshDatabase;

    private const LISTED = 'listed@example.com';

    private const STRANGER = 'stranger@example.com';

    /** The signed-in person, on the list so her own notices are not what is counted. */
    private const ACTOR = 'owner@example.com';

    private const LIST = self::LISTED.', '.self::ACTOR;

    private const NOT_SENT = 'This is a test site that only sends email to listed addresses, so the email to stranger@example.com was not sent.';

    // The one place that is asked.

    public function test_the_list_can_be_asked_beforehand_and_agrees_with_what_it_does_to_an_email(): void
    {
        $list = app(MailOnlyTo::class);

        foreach ([null, '', '   '] as $off) {
            config(['site.mail.only_to' => $off]);
            $this->assertFalse($list->isOn());
            $this->assertTrue($list->allows(self::STRANGER));
            $this->assertFalse(MailNotSent::to(self::STRANGER));
        }

        config(['site.mail.only_to' => ' Listed@Example.com , not-an-address']);
        $this->assertTrue($list->isOn());
        $this->assertTrue($list->allows(self::LISTED));
        $this->assertTrue($list->allows('  LISTED@example.COM '));
        $this->assertFalse($list->allows(self::STRANGER));
        $this->assertFalse($list->allows('not-an-address'));
        $this->assertFalse($list->allows('not-'.self::LISTED));
        $this->assertFalse($list->allows(''));

        // Fails safe, as the mailer does: on, and nobody is let through.
        foreach ([',', self::LISTED.';'.self::STRANGER, true] as $broken) {
            config(['site.mail.only_to' => $broken]);
            $this->assertTrue($list->isOn());
            $this->assertFalse($list->allows(self::LISTED));
            $this->assertTrue(MailNotSent::to(self::LISTED));
        }
    }

    // Invitations.

    public function test_inviting_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain($list);
            $owner = $this->owner();

            $response = $this->people($owner, 'post', route('studio.people.invitations.store'), ['name' => 'Ada', 'email' => $address, 'role' => 'editor']);

            $response->assertRedirect(route('studio.people'))->assertSessionHasNoErrors();
            $this->assertConfirmed($response, $way);
            $this->assertSame($address, Invitation::query()->sole()->email, $way);

            if ($withheld) {
                $response->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'The invitation to Ada is in the list of people invited. '.self::NOT_SENT]);
                $this->assertSame([], $this->sentTo(), $way);
            } else {
                $response->assertInertiaFlashMissing('toast');
                $this->assertSame([$address], $this->sentTo(), $way);
            }
        }
    }

    public function test_sending_an_invitation_again_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain(null);
            $owner = $this->owner();
            $invitation = app(InvitePerson::class)($owner, 'Ada', $address, UserRole::Editor);
            $hash = $invitation->fresh()?->token_hash;
            $this->startAgain($list, keepDatabase: true);

            $response = $this->people($owner, 'post', route('studio.people.invitations.resend', $invitation));

            $response->assertRedirect(route('studio.people'))->assertSessionHasNoErrors();
            $this->assertConfirmed($response, $way);
            $this->assertNotSame($hash, $invitation->fresh()?->token_hash, 'The link is new all the same.');

            if ($withheld) {
                $response->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'The invitation to Ada has a new link, and the earlier link no longer works. '.self::NOT_SENT]);
                $this->assertSame([], $this->sentTo(), $way);
            } else {
                $response->assertInertiaFlashMissing('toast');
                $this->assertSame([$address], $this->sentTo(), $way);
            }
        }
    }

    public function test_cancelling_an_invitation_sends_nothing_and_says_nothing_new_with_a_list(): void
    {
        $owner = $this->owner();
        $invitation = app(InvitePerson::class)($owner, 'Ada', self::STRANGER, UserRole::Editor);
        $this->startAgain(self::LIST, keepDatabase: true);

        $this->people($owner, 'delete', route('studio.people.invitations.cancel', $invitation))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlashMissing('toast');
    }

    // The owner's set-up link and reset.

    public function test_a_new_set_up_link_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain($list);
            $owner = $this->owner();
            $ada = User::factory()->editor()->withoutTwoFactor()->create(['name' => 'Ada', 'email' => $address]);

            $response = $this->people($owner, 'post', route('studio.people.set-up-link', $ada));

            $response->assertRedirect(route('studio.people'))->assertSessionHasNoErrors();
            $this->assertConfirmed($response, $way);
            $this->assertTrue(SetUpLink::query()->where('user_id', $ada->id)->exists(), 'The link is made all the same.');

            if ($withheld) {
                $response->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'A new set-up link was made for Ada, and any earlier link no longer works. '.self::NOT_SENT]);
                $this->assertSame([], $this->sentTo(), $way);
            } else {
                $response->assertInertiaFlashMissing('toast');
                $this->assertSame([$address], $this->sentTo(), $way);
            }
        }
    }

    public function test_resetting_two_factor_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain($list);
            $owner = $this->owner();
            $ada = User::factory()->editor()->create(['name' => 'Ada', 'email' => $address]);

            $response = $this->people($owner, 'post', route('studio.people.reset-two-factor', $ada));

            $response->assertRedirect(route('studio.people'))->assertSessionHasNoErrors();
            $this->assertConfirmed($response, $way);
            $this->assertNull($ada->fresh()?->two_factor_confirmed_at, 'The reset is done all the same.');

            if ($withheld) {
                $response->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Ada’s second step is reset. '.self::NOT_SENT]);
                $this->assertSame([], $this->sentTo(), $way);
            } else {
                $response->assertInertiaFlashMissing('toast');
                $this->assertSame([$address], $this->sentTo(), $way);
            }
        }
    }

    public function test_a_refused_people_action_is_refused_as_before_and_says_nothing_about_mail(): void
    {
        $this->startAgain(self::LIST);
        $admin = User::factory()->administrator()->create(['email' => self::ACTOR]);
        $ada = User::factory()->editor()->create(['email' => self::STRANGER]);

        // Only an owner resets someone's second step.
        $this->people($admin, 'post', route('studio.people.reset-two-factor', $ada))
            ->assertSessionHasErrors('person', errorBag: 'default')
            ->assertInertiaFlashMissing('toast');

        $this->assertNotNull($ada->fresh()?->two_factor_confirmed_at);
    }

    // Changing one's own email address.

    public function test_asking_to_change_email_address_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain($list);
            $user = User::factory()->editor()->create(['email' => self::ACTOR]);

            $response = $this->actingAs($user)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->post(route('account-email.store'), ['email' => $address]);

            $response->assertRedirect(route('account-email.show'))->assertSessionHasNoErrors();
            $this->assertSame($address, $user->fresh()?->pending_email, $way);
            $this->assertSame(self::ACTOR, $user->fresh()?->email, $way);

            if ($withheld) {
                $response->assertInertiaFlash('toast', ['type' => 'warning', 'message' => 'Your email address stays as it is. '.self::NOT_SENT]);
                // Her current address, which is listed, still hears of it.
                $this->assertSame([self::ACTOR], $this->sentTo(), $way);
            } else {
                $response->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'We have sent a link to your new email address. Open it to finish the change.']);
                $this->assertEqualsCanonicalizing([$address, self::ACTOR], $this->sentTo(), $way);
            }

            $this->get(route('account-email.show'))
                ->assertInertia(fn (Assert $page) => $page
                    ->component('studio/account/email')
                    ->where('pendingEmail', $address)
                    ->where('linkNotSent', $withheld));
        }
    }

    public function test_the_email_screen_with_nothing_pending_says_nothing_about_a_link(): void
    {
        $this->startAgain(self::LIST);
        $user = User::factory()->editor()->create(['email' => self::STRANGER]);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('account-email.show'))
            ->assertInertia(fn (Assert $page) => $page->where('pendingEmail', null)->where('linkNotSent', false));
    }

    public function test_confirming_a_change_says_what_it_always_has_because_it_never_spoke_of_an_email(): void
    {
        foreach ([null, self::LIST] as $list) {
            $this->startAgain($list);
            // The old address, which is told of the change, is not listed.
            $user = User::factory()->editor()->create(['email' => self::STRANGER]);
            $user->forceFill(['pending_email' => self::LISTED, 'pending_email_requested_at' => now()])->save();

            $this->actingAs($user)
                ->get(URL::temporarySignedRoute('email-change.confirm', now()->addMinutes(5), ['id' => $user->getKey(), 'hash' => EmailChange::hash(self::LISTED)]))
                ->assertRedirect(route('profile.edit'))
                ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'You now sign in with listed@example.com.']);

            $this->assertSame($list === null ? [self::STRANGER] : [], $this->sentTo());
        }
    }

    // "Send the confirmation email again", for an address not yet confirmed.

    public function test_asking_for_the_confirmation_email_again_says_not_sent_only_for_an_address_the_list_withholds(): void
    {
        $this->skipUnlessFortifyHas(Features::emailVerification());

        foreach ($this->threeWays() as $way => [$list, $address, $withheld]) {
            $this->startAgain($list);
            $user = User::factory()->editor()->unverified()->create(['email' => $address]);

            $response = $this->actingAs($user)->from(route('verification.notice'))->post(route('verification.send'));

            $response->assertRedirect(route('verification.notice'))
                ->assertSessionHas('status', $withheld ? VerificationLinkSent::NOT_SENT : Fortify::VERIFICATION_LINK_SENT)
                ->assertInertiaFlashMissing('toast');
            $this->assertSame($withheld ? [] : [$address], $this->sentTo(), $way);
        }

        $this->assertSame('verification-link-sent', Fortify::VERIFICATION_LINK_SENT);
        $this->assertSame('verification-link-not-sent', VerificationLinkSent::NOT_SENT);
    }

    // The line in the studio's frame.

    public function test_only_owners_and_administrators_are_told_of_the_list_and_only_when_there_is_one(): void
    {
        $told = function (?User $user, string $route): bool {
            $this->flushSession();
            $this->app['auth']->forgetGuards();
            $request = $user === null ? $this : $this->actingAs($user);
            $response = $request->get(route($route))->assertOk();
            $props = $response->viewData('page')['props'];

            // Whoever is told, nobody is shown who is on the list.
            $response->assertDontSee(self::LISTED);
            $response->assertDontSee('MAIL_ONLY_TO');

            $this->assertIsBool($props['mailToListedOnly']);

            return $props['mailToListedOnly'];
        };

        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        config(['site.mail.only_to' => null]);
        foreach ([$owner, $admin, $editor] as $user) {
            $this->assertFalse($told($user, 'studio.home'), 'Without a list nobody is told of one.');
        }
        $this->assertFalse($told(null, 'login'));

        config(['site.mail.only_to' => self::LISTED]);
        $this->assertTrue($told($owner, 'studio.home'));
        $this->assertTrue($told($admin, 'studio.home'));
        $this->assertFalse($told($editor, 'studio.home'));
        $this->assertFalse($told(null, 'login'));
        $this->assertFalse($told(null, 'password.request'));

        // A list of nothing but commas is on (it sends to nobody).
        config(['site.mail.only_to' => ',']);
        $this->assertTrue($told($owner, 'studio.home'));
        $this->assertFalse($told($editor, 'studio.home'));
    }

    // Signed-out screens answer as they always have: they say nothing of
    // whether an address is known, so nothing of whether it is listed.

    public function test_forgot_password_answers_the_same_with_or_without_a_list_listed_or_not(): void
    {
        $answers = [];

        foreach ([
            'no list' => [null, self::STRANGER, [self::STRANGER]],
            'listed' => [self::LIST, self::LISTED, [self::LISTED]],
            'not listed' => [self::LIST, self::STRANGER, []],
            'no account' => [self::LIST, 'nobody-here@example.com', []],
        ] as $way => [$list, $address, $sent]) {
            $this->startAgain($list);
            User::factory()->editor()->create(['email' => self::LISTED]);
            User::factory()->editor()->create(['email' => self::STRANGER]);

            $response = $this->from(route('password.request'))->post(route('password.email'), ['email' => $address]);
            $response->assertInertiaFlashMissing('toast');
            $answers[$way] = [
                $response->getStatusCode(),
                $response->headers->get('Location'),
                $response->getSession()?->get('status'),
                $response->getSession()?->get('errors')?->all(),
            ];
            $this->assertSame($sent, $this->sentTo(), $way);

            // The screen she lands on, word for word apart from its token.
            $page = $this->get(route('password.request'))->assertOk()->viewData('page');
            $answers[$way][] = [$page['component'], collect($page['props'])->except(['auth', 'errors'])->all()];
        }

        $this->assertNotNull($answers['no list'][2]);

        foreach ($answers as $way => $answer) {
            $this->assertSame($answers['no list'], $answer, $way);
        }
    }

    public function test_a_paused_sign_in_answers_the_same_with_or_without_a_list_listed_or_not(): void
    {
        $answers = [];
        $run = 0;

        foreach ([
            'no list' => [null, self::STRANGER, [self::STRANGER]],
            'listed' => [self::LIST, self::LISTED, [self::LISTED]],
            'not listed' => [self::LIST, self::STRANGER, []],
        ] as $way => [$list, $address, $sent]) {
            $this->startAgain($list);
            $this->app['cache']->flush();
            $run++;
            User::factory()->editor()->create(['email' => $address]);

            // Four per IP, so the route's per-minute limit never steps in.
            for ($i = 0; $i < SignInLimits::PASSWORD_FAILURES; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => "203.0.{$run}.".intdiv($i, 4)])
                    ->post(route('login.store'), ['email' => $address, 'password' => 'wrong-'.$i]);
            }

            $response = $this->withServerVariables(['REMOTE_ADDR' => "198.51.{$run}.250"])
                ->from(route('login'))
                ->post(route('login.store'), ['email' => $address, 'password' => 'password']);
            $response->assertSessionHasErrors('email')->assertInertiaFlashMissing('toast');
            $this->assertGuest();

            $answers[$way] = [
                $response->getStatusCode(),
                $response->headers->get('Location'),
                $response->getSession()?->get('errors')?->all(),
                $response->getSession()?->get('status'),
            ];
            // The notice of the pause is hers alone, and withheld if she is not listed.
            $this->assertSame($sent, $this->sentTo(), $way);
        }

        foreach ($answers as $way => $answer) {
            $this->assertSame($answers['no list'], $answer, $way);
        }
    }

    // Helpers.

    /**
     * @return array<string, array{string|null, string, bool}> the list, the address written to, whether it is withheld
     */
    private function threeWays(): array
    {
        return [
            'no list' => [null, self::STRANGER, false],
            'a list, and listed' => [self::LIST, self::LISTED, false],
            'a list, and not listed' => [self::LIST, self::STRANGER, true],
        ];
    }

    /** An empty database, session and outbox, and this list. */
    private function startAgain(?string $list, bool $keepDatabase = false): void
    {
        if (! $keepDatabase) {
            User::query()->get()->each(fn (User $user) => $user->forceFill(['email' => Str::uuid().'@gone.example'])->saveQuietly());
            Invitation::query()->delete();
        }

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        Mail::mailer()->getSymfonyTransport()->flush();
        config(['site.mail.only_to' => $list]);
    }

    private function owner(): User
    {
        return User::query()->where('email', self::ACTOR)->first()
            ?? User::factory()->owner()->create(['email' => self::ACTOR]);
    }

    /**
     * A People request as the screen makes it: password confirmed, from
     * People, asking for the request to be confirmed as carried out.
     *
     * @param  array<string, string>  $data
     */
    private function people(User $actor, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($actor)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'))
            ->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->{$method}($url, $data);
    }

    /** The action was carried out, and the screen is told so, list or no list. */
    private function assertConfirmed(TestResponse $response, string $way): void
    {
        $this->assertNotNull($response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false), $way);
    }

    /**
     * Who the mail server was handed mail for.
     *
     * @return list<string>
     */
    private function sentTo(): array
    {
        $to = [];

        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $message) {
            foreach ($message->getEnvelope()->getRecipients() as $recipient) {
                $to[] = $recipient->getAddress();
            }
        }

        return $to;
    }
}
