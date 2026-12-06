<?php

namespace Tests\Feature\People;

use App\Actions\People\InvitePerson;
use App\Actions\People\ResendInvitation;
use App\Enums\UserRole;
use App\Http\Middleware\ConfirmSubmissions;
use App\Models\Invitation;
use App\Models\SetUpLink;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Follow-up review (second reviewer) of People after D-105: the gaps the
 * earlier matrix left. Every request goes through the real routes.
 */
class PeopleFollowUpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /**
     * No path in the app gives anyone two roles (only syncRoles with one
     * value, and CreateOwner on a new user), but if one ever existed the
     * policy must read the higher role: an administrator may not act on
     * someone who is an administrator and an editor, and may not act on an
     * owner who is also an editor.
     */
    public function test_an_administrator_cannot_act_on_someone_holding_a_higher_role_besides_editor(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        foreach ([['administrator', 'editor'], ['owner', 'editor']] as $roles) {
            $target = User::factory()->create();
            $target->syncRoles($roles);

            foreach ([
                ['post', route('studio.people.disable', $target), []],
                ['put', route('studio.people.role', $target), ['role' => 'editor']],
            ] as [$method, $url, $data]) {
                $this->hit($admin, $method, $url, $data)->assertSessionHasErrors('person');
            }

            $this->assertFalse($target->fresh()?->isDisabled());
            $this->assertEqualsCanonicalizing($roles, $target->fresh()?->getRoleNames()->all());
        }
    }

    /**
     * An administrator who sends again an owner's invitation to be an editor
     * becomes its inviter: the role stays editor, and from then on the
     * invitation lives or dies with her. Harmless for authority (it never
     * becomes more than editor), but an owner's invitation can be killed this
     * way: she sends it again, then is demoted to editor.
     */
    public function test_an_administrator_taking_over_an_owners_editor_invitation_never_raises_it(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $invitation = app(InvitePerson::class)($owner, 'Ed', 'ed@example.com', UserRole::Editor);

        $this->hit($admin, 'post', route('studio.people.invitations.resend', $invitation))->assertSessionHasNoErrors();
        $this->assertSame($admin->id, $invitation->fresh()?->invited_by);
        $this->assertSame(UserRole::Editor, $invitation->fresh()?->role);

        // Nothing lets the request choose a role or an inviter.
        $this->hit($admin, 'post', route('studio.people.invitations.resend', $invitation), ['role' => 'owner', 'invited_by' => $owner->id]);
        $this->assertSame(UserRole::Editor, $invitation->fresh()?->role);
        $this->assertSame($admin->id, $invitation->fresh()?->invited_by);
    }

    /**
     * Stale-page cases of ConfirmSubmissions: a People action that changes
     * nothing because the state is already what was asked is confirmed, and
     * what the page then says is true. The one exception is the failing
     * PeopleSubmissionTest case (cancel of an invitation accepted
     * meanwhile).
     */
    public function test_no_op_people_actions_are_confirmed_only_when_what_they_say_is_true(): void
    {
        $owner = User::factory()->owner()->create();
        $off = User::factory()->editor()->disabled()->create();
        $on = User::factory()->editor()->create();
        $cancelled = app(InvitePerson::class)($owner, 'C', 'c@example.com', UserRole::Editor);
        $cancelled->forceFill(['cancelled_at' => now(), 'token_hash' => null])->save();
        $accepted = app(InvitePerson::class)($owner, 'A', 'a@example.com', UserRole::Editor);
        $accepted->forceFill(['accepted_at' => now(), 'token_hash' => null])->save();
        User::factory()->editor()->create(['email' => 'a@example.com']);

        // Already so: confirmed, and true.
        $this->confirmed($this->hit($owner, 'post', route('studio.people.disable', $off), [], true));
        $this->assertTrue($off->fresh()?->isDisabled());
        $this->confirmed($this->hit($owner, 'post', route('studio.people.enable', $on), [], true));
        $this->assertFalse($on->fresh()?->isDisabled());
        $this->confirmed($this->hit($owner, 'delete', route('studio.people.invitations.cancel', $cancelled), [], true));

        // Sending again an accepted invitation: refused in words, not confirmed.
        $response = $this->hit($owner, 'post', route('studio.people.invitations.resend', $accepted), [], true);
        $response->assertSessionHasErrors('invitation');
        $this->assertNull($response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false));
    }

    /**
     * Security review B3 (was informational: an owner could reset the second
     * step of a turned-off person, which issued a set-up link that would
     * work if she were turned back on within its 72 hours). Now refused like
     * "send a set-up link": turn the account back on first. Nothing changes.
     */
    public function test_a_turned_off_persons_second_step_is_not_reset(): void
    {
        $owner = User::factory()->owner()->create();
        $off = User::factory()->editor()->disabled()->create();
        $secret = $off->two_factor_secret;

        $this->hit($owner, 'post', route('studio.people.reset-two-factor', $off))
            ->assertSessionHasErrors(['person' => 'Turn this account back on first.']);

        $this->assertFalse(SetUpLink::query()->where('user_id', $off->id)->exists());
        $this->assertSame($secret, $off->fresh()?->two_factor_secret);
        Notification::assertNothingSentTo($off);
    }

    /**
     * Invitee names are collapsed to one line and otherwise kept as typed,
     * angle brackets included: every place that shows a name escapes it
     * (App\Support\PersonName). Changed with that decision: this test
     * expected the tags to be stripped.
     */
    public function test_invitee_names_are_one_line_as_typed(): void
    {
        $owner = User::factory()->owner()->create();
        $this->hit($owner, 'post', route('studio.people.invitations.store'), [
            'name' => "Ada\n===\n<b>URGENT</b> [x](https://evil.example)",
            'email' => 'ada@example.com',
            'role' => 'editor',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Ada === <b>URGENT</b> [x](https://evil.example)', Invitation::query()->sole()->name);
        Notification::assertSentOnDemandTimes(InvitationToStudio::class, 1);
    }

    /**
     * Sending again by someone allowed swaps the link: the old token's hash
     * is gone, and the email carries a different link.
     */
    public function test_sending_again_replaces_the_stored_hash(): void
    {
        $owner = User::factory()->owner()->create();
        $invitation = app(InvitePerson::class)($owner, 'Ed', 'ed@example.com', UserRole::Editor);
        $before = $invitation->fresh()?->token_hash;

        app(ResendInvitation::class)($owner, $invitation);

        $this->assertNotNull($invitation->fresh()?->token_hash);
        $this->assertNotSame($before, $invitation->fresh()?->token_hash);
    }

    private function confirmed(TestResponse $response): void
    {
        $response->assertSessionHasNoErrors();
        $this->assertNotNull($response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false), 'Not confirmed.');
    }

    private function hit(User $actor, string $method, string $url, array $data = [], bool $submission = false): TestResponse
    {
        Auth::forgetGuards();
        $this->flushSession();

        $request = $this->actingAs(User::query()->findOrFail($actor->id))
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'));

        if ($submission) {
            $request = $request->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid());
        }

        return $request->{$method}($url, $data);
    }
}
