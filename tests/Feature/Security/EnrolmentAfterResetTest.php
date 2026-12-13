<?php

namespace Tests\Feature\Security;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Models\User;
use App\Security\FactorEnrolment;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Follow-up security review: an enrolment that was already under way in a
 * session when an owner's reset ended that session.
 *
 * The interleaving: the request POST /user/passkeys of session S passes
 * StartSession and the auth middleware (S's row still exists), then waits
 * for the person's row lock in FactorEnrolment::add() while the owner's
 * reset (ResetTwoFactor, which locks the same row) deletes every passkey
 * and every session, S included, and commits. The enrolment then takes the
 * lock, finds no factor ("first factor"), writes the passkey, runs
 * RevokeAccess (nothing left to revoke) and regenerates S, which saves the
 * signed-in session under a new id: an insert, so it survives the reset.
 *
 * Nothing in FactorEnrolment, StorePasskey or ConfirmTwoFactorAuthentication
 * checks, once the lock is held, that the session making the change still
 * exists. The test runs the two steps in that order in one process; the
 * real race was not reproduced with concurrent connections.
 */
class EnrolmentAfterResetTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Security review A4, found failing and fixed. Passkey variant: the passkey
     * written by the enrolment that waited is kept after the reset.
     */
    public function test_a_passkey_enrolment_that_waited_for_the_reset_does_not_keep_its_passkey(): void
    {
        [$owner, $victim, $staleUser, $session] = $this->signedInSessionAboutToBeReset(User::factory()->editor()->create());

        app(ResetTwoFactor::class)($owner, $victim);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $victim->getKey())->count(), 'The reset did not end the session.');

        try {
            app(FactorEnrolment::class)->add($staleUser, fn () => $staleUser->passkeys()->forceCreate([
                'name' => 'Attacker key', 'credential_id' => 'attacker', 'credential' => ['x' => 'y'],
            ]));
        } catch (\Throwable) {
            // Refusing is a correct outcome.
        }
        $session->save();

        $this->assertSame(0, $victim->passkeys()->count(), 'A passkey registered by a session the owner\'s reset had ended was kept after the reset.');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $victim->getKey())->count(), 'A session the owner\'s reset had ended came back under a new id.');
    }

    /**
     * Security review A4, found failing and fixed. App variant: she had only a
     * passkey; the session (hers, on the lost laptop) had started setting up
     * the app. Fortify's confirm checks the code against the secret of the
     * model loaded before the reset, so the code is accepted; the reset had
     * already cleared the secret, so no factor results, but FactorEnrolment
     * still sees a first factor and regenerates the ended session, which
     * comes back as a signed-in, freshly confirmed session of an account
     * with no second factor: it can set up an app of its own before she
     * opens her set-up link.
     */
    public function test_an_app_confirmation_that_waited_for_the_reset_does_not_bring_the_session_back(): void
    {
        $victim = User::factory()->editor()->withoutTwoFactor()->create();
        $victim->passkeys()->forceCreate(['name' => 'Her key', 'credential_id' => 'hers', 'credential' => ['x' => 'y']]);
        $engine = new Google2FA;
        $secret = $engine->generateSecretKey();
        $victim->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret)])->save();

        [$owner, $victim, $staleUser, $session] = $this->signedInSessionAboutToBeReset($victim);
        $code = $engine->getCurrentOtp($secret);

        app(ResetTwoFactor::class)($owner, $victim);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $victim->getKey())->count(), 'The reset did not end the session.');

        try {
            app(ConfirmTwoFactorAuthentication::class)($staleUser, $code);
        } catch (\Throwable) {
            // Refusing is a correct outcome.
        }
        $session->save();

        $this->assertFalse($victim->fresh()?->hasSecondFactor());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $victim->getKey())->count(), 'A session the owner\'s reset had ended came back under a new id.');
    }

    /**
     * Turned off while the enrolment waited for the lock. Turning someone
     * off ends her sessions, which the check above already catches; this
     * holds on its own, whatever the sessions show.
     */
    public function test_an_enrolment_for_a_turned_off_person_is_refused(): void
    {
        $user = User::factory()->editor()->withoutTwoFactor()->create();
        $stale = User::query()->findOrFail($user->getKey());
        $user->forceFill(['disabled_at' => now()])->save();
        $ran = false;

        try {
            app(FactorEnrolment::class)->add($stale, function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('An enrolment went ahead for a person who is turned off.');
        } catch (AuthenticationException $refused) {
            $this->assertSame(FactorEnrolment::SIGNED_OUT, $refused->getMessage());
        }

        $this->assertFalse($ran);
    }

    /**
     * The session's row is there but is no longer hers (it was signed out
     * and stored again as a visitor's). That is not her session any more.
     */
    public function test_an_enrolment_from_a_session_no_longer_hers_is_refused(): void
    {
        [, $victim, $staleUser, $session] = $this->signedInSessionAboutToBeReset(User::factory()->editor()->withoutTwoFactor()->create());
        DB::table('sessions')->where('id', $session->getId())->update(['user_id' => null]);

        $this->expectException(AuthenticationException::class);

        try {
            app(FactorEnrolment::class)->add($staleUser, fn () => $staleUser->passkeys()->forceCreate([
                'name' => 'Key', 'credential_id' => 'k', 'credential' => ['x' => 'y'],
            ]));
        } finally {
            $this->assertSame(0, $victim->passkeys()->count());
        }
    }

    /**
     * A database-stored, signed-in session of $victim on the current
     * request, and the person as that request loaded her.
     *
     * @return array{User, User, User, Session}
     */
    private function signedInSessionAboutToBeReset(User $victim): array
    {
        Notification::fake();
        config(['session.driver' => 'database']);
        $owner = User::factory()->owner()->create();

        $staleUser = User::query()->findOrFail($victim->getKey());
        $this->actingAs($staleUser);
        $session = $this->app['session']->driver();
        $session->start();
        $session->put('auth.password_confirmed_at', time());
        $session->save();
        $this->app['request']->setLaravelSession($session);
        $this->assertSame(1, DB::table('sessions')->where('id', $session->getId())->where('user_id', $victim->getKey())->count(), 'The set-up did not store the session.');

        return [$owner, $victim, $staleUser, $session];
    }
}
