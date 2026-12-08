<?php

namespace Tests\Feature\People;

use App\Actions\People\ChangeRole;
use App\Actions\People\InvitePerson;
use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use App\Security\LinkToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Follow-up security review of People: the owner-only rule over
 * administrators (D-105) as an exhaustive matrix, walked through the real
 * routes (middleware, controller, action, policy), never the policy alone.
 *
 * Every cell: a fresh target, the request as the actor (read afresh from the
 * database, fresh authentication in the session), then "done" (no error, the
 * stored state changed or was already so) or "refused" (an error in words or
 * a 403 / sign-out, and nothing stored changed). Mismatches are collected and
 * reported together.
 */
class PeopleAuthorityMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ACTORS = ['owner', 'administrator', 'editor', 'no role', 'disabled owner', 'disabled administrator'];

    private const TARGETS = ['owner', 'administrator', 'editor', 'no role', 'self'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_every_person_action_by_every_actor_on_every_target(): void
    {
        // A spare enabled owner, so the last-owner rule never decides a cell.
        User::factory()->owner()->create(['name' => 'Spare Owner']);

        $actions = ['role:owner', 'role:administrator', 'role:editor', 'disable', 'enable', 'reset', 'set-up-link'];
        $mismatches = [];
        $cells = 0;

        foreach (self::ACTORS as $actorKind) {
            foreach (self::TARGETS as $targetKind) {
                foreach ($actions as $action) {
                    $actor = $this->person($actorKind);
                    $target = $targetKind === 'self'
                        ? $actor
                        : $this->person($targetKind, disabled: $action === 'enable', withFactor: $action !== 'set-up-link');

                    [$method, $route, $data] = match ($action) {
                        'role:owner' => ['put', 'studio.people.role', ['role' => 'owner']],
                        'role:administrator' => ['put', 'studio.people.role', ['role' => 'administrator']],
                        'role:editor' => ['put', 'studio.people.role', ['role' => 'editor']],
                        'disable' => ['post', 'studio.people.disable', []],
                        'enable' => ['post', 'studio.people.enable', []],
                        'reset' => ['post', 'studio.people.reset-two-factor', []],
                        'set-up-link' => ['post', 'studio.people.set-up-link', []],
                    };

                    $expected = $this->expectedForPerson($actorKind, $targetKind, $action);
                    if ($expected === 'done' && $action === 'role:'.match ($targetKind) {
                        'no role' => '-', default => $targetKind
                    }) {
                        $expected = 'done (unchanged)';
                    }
                    $before = $this->state();
                    $response = $this->hit($actor, $method, route($route, $target), $data);
                    $actual = $this->outcome($response, $before);
                    $cells++;

                    if ($actual !== $expected) {
                        $mismatches[] = sprintf('%s → %s → %s: expected %s, got %s (%d)', $actorKind, $targetKind, $action, $expected, $actual, $response->getStatusCode());
                    }
                }
            }
        }

        $this->assertSame([], $mismatches, "Person matrix ({$cells} cells) mismatches:\n".implode("\n", $mismatches));
        $this->assertSame(210, $cells);
    }

    public function test_every_invitation_action_by_every_actor_for_every_role_and_state(): void
    {
        User::factory()->owner()->create(['name' => 'Spare Owner']);
        $sender = User::factory()->owner()->create(['name' => 'Sending Owner']);

        $mismatches = [];
        $cells = 0;

        foreach (self::ACTORS as $actorKind) {
            foreach (UserRole::cases() as $role) {
                // Invite with this role.
                $actor = $this->person($actorKind);
                $email = 'new-'.$cells.'@example.com';
                $before = $this->state();
                $response = $this->hit($actor, 'post', route('studio.people.invitations.store'), ['name' => 'New Person', 'email' => $email, 'role' => $role->value]);
                $actual = $this->outcome($response, $before);
                $expected = $this->expectedForInvitation($actorKind, $role);
                $cells++;
                if ($actual !== $expected) {
                    $mismatches[] = "{$actorKind} → invite as {$role->value}: expected {$expected}, got {$actual}";
                }

                // Replace an expired invitation with this role by inviting its address as an editor.
                $expired = $this->invitation($sender, $role, expired: true);
                $before = $this->state();
                $response = $this->hit($actor, 'post', route('studio.people.invitations.store'), ['name' => 'Again', 'email' => $expired->email, 'role' => 'editor']);
                $actual = $this->outcome($response, $before);
                $expected = $this->expectedForInvitation($actorKind, $role);
                $cells++;
                if ($actual !== $expected) {
                    $mismatches[] = "{$actorKind} → replace expired {$role->value} invitation by inviting: expected {$expected}, got {$actual}";
                }

                foreach (['live' => false, 'expired' => true] as $state => $isExpired) {
                    foreach (['resend' => ['post', 'studio.people.invitations.resend'], 'cancel' => ['delete', 'studio.people.invitations.cancel']] as $op => [$method, $route]) {
                        $invitation = $this->invitation($sender, $role, expired: $isExpired);
                        $before = $this->state();
                        $response = $this->hit($actor, $method, route($route, $invitation));
                        $actual = $this->outcome($response, $before);
                        $expected = $this->expectedForInvitation($actorKind, $role);
                        $cells++;
                        if ($actual !== $expected) {
                            $mismatches[] = "{$actorKind} → {$op} {$state} {$role->value} invitation: expected {$expected}, got {$actual}";
                        }
                        if ($actual === 'done' && $op === 'resend') {
                            $this->assertSame($actor->id, $invitation->fresh()?->invited_by, 'The re-sender did not become the inviter.');
                            $this->assertSame($role, $invitation->fresh()?->role, 'Sending again changed the role.');
                        }
                    }
                }
            }
        }

        $this->assertSame([], $mismatches, "Invitation matrix ({$cells} cells) mismatches:\n".implode("\n", $mismatches));
    }

    /**
     * Accepting, as the inviter is now: open, show and accept, through the
     * routes, for every inviter kind and every role.
     */
    public function test_acceptance_follows_the_inviter_as_they_are_now(): void
    {
        $mismatches = [];
        $inviterKinds = ['owner', 'administrator', 'editor', 'no role', 'disabled owner', 'disabled administrator', 'owner demoted to administrator', 'administrator demoted to editor', 'deleted'];

        foreach ($inviterKinds as $kind) {
            foreach (UserRole::cases() as $role) {
                $inviter = match ($kind) {
                    'owner demoted to administrator' => $this->person('owner'),
                    'administrator demoted to editor' => $this->person('administrator'),
                    'deleted' => $this->person('editor'),
                    default => $this->person($kind),
                };
                $token = LinkToken::generate();
                $invitation = Invitation::factory()->withToken($token)->role($role)->create(['invited_by' => $inviter->id]);

                if ($kind === 'owner demoted to administrator') {
                    User::factory()->owner()->create();
                    $inviter->syncRoles(['administrator']);
                } elseif ($kind === 'administrator demoted to editor') {
                    $inviter->syncRoles(['editor']);
                } elseif ($kind === 'deleted') {
                    DB::table('invitations')->where('id', $invitation->id)->update(['invited_by' => null]);
                }

                $expected = match (true) {
                    $kind === 'owner' => 'usable',
                    $kind === 'administrator' && $role === UserRole::Editor => 'usable',
                    $kind === 'owner demoted to administrator' && $role === UserRole::Editor => 'usable',
                    default => 'dead',
                };

                Auth::forgetGuards();
                $this->flushSession();
                $this->travel(2)->minutes(); // out of the accept rate limit
                $this->get(route('invitation.open', ['token' => $token]))->assertStatus(303);
                $component = $this->get(route('invitation.show'))->viewData('page')['component'] ?? null;
                $this->post(route('invitation.accept'), ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1']);
                $made = User::query()->where('email', $invitation->email)->first();

                $actual = match (true) {
                    $component === 'auth/accept-invitation' && $made !== null && $made->studioRole() === $role => 'usable',
                    $component === 'auth/link-unusable' && $made === null => 'dead',
                    default => "inconsistent ({$component}, ".($made ? 'made '.$made->studioRole()?->value : 'none').')',
                };

                if ($actual !== $expected) {
                    $mismatches[] = "inviter {$kind}, role {$role->value}: expected {$expected}, got {$actual}";
                }
                Auth::guard('web')->logout();
            }
        }

        $this->assertSame([], $mismatches, implode("\n", $mismatches));
    }

    /**
     * A demoted administrator loses People on her very next request, signed in
     * by session exactly as in production (the guard reads her afresh).
     */
    public function test_a_demoted_administrator_loses_people_on_the_next_request(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();
        $session = [Auth::guard('web')->getName() => $admin->id, 'auth.password_confirmed_at' => time()];

        // Warm the permission cache and her session.
        $this->withSession($session)->get(route('studio.people'))->assertOk();

        app(ChangeRole::class)($owner, $admin, UserRole::Editor);

        Auth::forgetGuards();
        $this->withSession($session)->get(route('studio.people'))->assertForbidden();
        Auth::forgetGuards();
        $this->withSession($session)->post(route('studio.people.disable', $editor))->assertForbidden();
        $this->assertFalse($editor->fresh()?->isDisabled());
    }

    // Helpers.

    private function expectedForPerson(string $actor, string $target, string $action): string
    {
        if (! in_array($actor, ['owner', 'administrator'], true) || $target === 'self') {
            return 'refused';
        }

        if ($actor === 'owner') {
            return 'done';
        }

        // An administrator: editors only, and only disable / enable.
        return $target === 'editor' && in_array($action, ['disable', 'enable'], true) ? 'done' : 'refused';
    }

    private function expectedForInvitation(string $actor, UserRole $role): string
    {
        return match (true) {
            $actor === 'owner' => 'done',
            $actor === 'administrator' && $role === UserRole::Editor => 'done',
            default => 'refused',
        };
    }

    private function person(string $kind, bool $disabled = false, bool $withFactor = true): User
    {
        $factory = User::factory();
        $factory = $withFactor ? $factory : $factory->withoutTwoFactor();
        $factory = match ($kind) {
            'owner', 'disabled owner' => $factory->owner(),
            'administrator', 'disabled administrator' => $factory->administrator(),
            'editor' => $factory->editor(),
            'no role' => $factory,
        };

        if ($disabled || str_starts_with($kind, 'disabled')) {
            $factory = $factory->disabled();
        }

        return $factory->create();
    }

    private function invitation(User $sender, UserRole $role, bool $expired): Invitation
    {
        $invitation = app(InvitePerson::class)($sender, 'Invited Person', 'inv-'.uniqid().'@example.com', $role);

        if ($expired) {
            $invitation->forceFill(['expires_at' => now()->subMinute()])->save();
        }

        return $invitation;
    }

    private function hit(User $actor, string $method, string $url, array $data = []): TestResponse
    {
        Auth::forgetGuards();
        $this->flushSession();

        return $this->actingAs(User::query()->findOrFail($actor->id))
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'))
            ->{$method}($url, $data);
    }

    private function outcome(TestResponse $response, string $before): string
    {
        $errors = session('errors');
        $hasErrors = $errors instanceof ViewErrorBag ? $errors->any() : ! empty($errors);
        $changed = $this->state() !== $before;

        if ($response->getStatusCode() === 403 || $hasErrors || ($response->isRedirect(route('login')))) {
            return $changed ? 'refused BUT CHANGED' : 'refused';
        }

        if ($response->isRedirect(route('studio.people'))) {
            return $changed ? 'done' : 'done (unchanged)';
        }

        return 'other';
    }

    private function state(): string
    {
        return json_encode([
            DB::table('users')->orderBy('id')->get(['id', 'disabled_at', 'two_factor_secret'])->toArray(),
            DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->toArray(),
            DB::table('invitations')->orderBy('id')->get(['id', 'token_hash', 'invited_by', 'cancelled_at', 'accepted_at', 'expires_at'])->toArray(),
            DB::table('set_up_links')->orderBy('id')->get(['id', 'user_id', 'token_hash'])->toArray(),
        ]);
    }
}
