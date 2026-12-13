<?php

namespace Tests\Feature\People;

use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Http\Middleware\ConfirmSubmissions;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Follow-up security review of People: can the screen be told "done" for
 * something that did not happen, in a way that misleads an owner about
 * someone's access? (ConfirmSubmissions, D-111.)
 */
class PeopleSubmissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * Security review B1, found failing and fixed: the cancel is now refused in
     * words (Invitations::alreadyJoined).
     *
     * The owner's People page still lists Ada's invitation (it was loaded
     * before Ada accepted). The owner clicks "Cancel invitation…". Ada has
     * already joined, so nothing is cancelled, but CancelInvitation returns
     * quietly for an invitation that is no longer pending, the controller
     * answers with a plain redirect and ConfirmSubmissions confirms it. The
     * page then says "The invitation to Ada is cancelled." (invitation-item.tsx)
     * while Ada has an account. ResendInvitation refuses the same case in
     * words; cancel should too.
     */
    public function test_cancelling_an_invitation_that_was_accepted_meanwhile_is_not_confirmed_as_done(): void
    {
        $owner = User::factory()->owner()->create();
        $invitation = app(InvitePerson::class)($owner, 'Ada', 'ada@example.com', UserRole::Administrator);

        // Ada accepts in her own browser.
        $link = null;
        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $n) use (&$link): bool {
            $link = $n->link;

            return true;
        });
        $this->get((string) $link);
        $this->post(route('invitation.accept'), ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1'])
            ->assertRedirect(route('studio.secure-account'));
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->assertNotNull(Invitation::query()->sole()->accepted_at);

        // The owner, from the stale page.
        $response = $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'))
            ->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->delete(route('studio.people.invitations.cancel', $invitation));

        $this->assertTrue(User::query()->where('email', 'ada@example.com')->exists(), 'Ada has an account.');
        $this->assertNull($response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false), 'A cancel that cancelled nothing, of an invitation already accepted, was confirmed as done.');
        $response->assertSessionHasErrors('invitation');
    }

    /**
     * The control: every People refusal (policy, validation, stale state) is
     * never confirmed, and a carried-out one is.
     */
    public function test_people_refusals_are_never_confirmed(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $otherAdmin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();
        $adminInvitation = app(InvitePerson::class)($owner, 'Adm', 'adm@example.com', UserRole::Administrator);

        $refused = [
            ['post', route('studio.people.disable', $otherAdmin), []],
            ['post', route('studio.people.enable', $otherAdmin), []],
            ['put', route('studio.people.role', $editor), ['role' => 'editor']],
            ['post', route('studio.people.reset-two-factor', $editor), []],
            ['post', route('studio.people.set-up-link', $editor), []],
            ['post', route('studio.people.invitations.resend', $adminInvitation), []],
            ['delete', route('studio.people.invitations.cancel', $adminInvitation), []],
            ['post', route('studio.people.invitations.store'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'administrator']],
            ['post', route('studio.people.disable', $admin), []],
        ];

        foreach ($refused as [$method, $url, $data]) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $response = $this->actingAs($admin->fresh() ?? $admin)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->from(route('studio.people'))
                ->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
                ->{$method}($url, $data);

            $this->assertNull($response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false), "Confirmed: {$method} {$url}");
        }

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($admin->fresh() ?? $admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'))
            ->withHeader(ConfirmSubmissions::HEADER, $id = (string) Str::uuid())
            ->post(route('studio.people.disable', $editor))
            ->assertCookie(ConfirmSubmissions::COOKIE, $id, encrypted: false);
    }
}
