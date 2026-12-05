<?php

namespace Tests\Feature\Access;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\People\AcceptInvitation;
use App\Actions\People\CancelInvitation;
use App\Actions\People\ChangeRole;
use App\Actions\People\DisablePerson;
use App\Actions\People\EnablePerson;
use App\Actions\People\InvitePerson;
use App\Actions\People\ResendInvitation;
use App\Actions\People\SendSetUpLink;
use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLogEntry;
use App\Models\Invitation;
use App\Models\User;
use App\Security\LinkToken;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * Ownership protection (decision D-063, plan section 9): one test per rule.
 * Rules are checked through the domain actions the People screen will call
 * where an action exists, and through the policy ability where the flow
 * itself comes in a later package (invitations, two-factor reset).
 */
class OwnershipProtectionTest extends TestCase
{
    use RefreshDatabase;

    // Only an owner can grant or remove the owner role.

    public function test_an_owner_can_make_someone_an_owner(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        app(ChangeRole::class)($owner, $admin, UserRole::Owner);

        $this->assertSame(UserRole::Owner, $admin->fresh()?->studioRole());
    }

    public function test_an_administrator_cannot_make_anyone_an_owner(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        $this->assertRefused(fn () => app(ChangeRole::class)($admin, $editor, UserRole::Owner));

        $this->assertSame(UserRole::Editor, $editor->fresh()?->studioRole());
    }

    public function test_an_owner_can_remove_the_owner_role_from_another_owner(): void
    {
        $owner = User::factory()->owner()->create();
        $other = User::factory()->owner()->create();

        app(ChangeRole::class)($owner, $other, UserRole::Administrator);

        $this->assertSame(UserRole::Administrator, $other->fresh()?->studioRole());
    }

    public function test_an_administrator_cannot_remove_the_owner_role(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        foreach ([UserRole::Administrator, UserRole::Editor] as $role) {
            $this->assertRefused(fn () => app(ChangeRole::class)($admin, $owner, $role));
        }

        $this->assertSame(UserRole::Owner, $owner->fresh()?->studioRole());
    }

    // An administrator cannot invite an owner.

    public function test_an_administrator_cannot_invite_an_owner_but_an_owner_can(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertFalse(Gate::forUser($admin)->allows('invite', [User::class, UserRole::Owner]));
        $this->assertTrue(Gate::forUser($admin)->allows('invite', [User::class, UserRole::Administrator]));
        $this->assertTrue(Gate::forUser($admin)->allows('invite', [User::class, UserRole::Editor]));
        $this->assertTrue(Gate::forUser($owner)->allows('invite', [User::class, UserRole::Owner]));
    }

    public function test_an_invitation_is_refused_when_the_inviter_has_since_lost_the_right(): void
    {
        // The same ability is asked again when an invitation is accepted
        // (package 11), against the inviter as they are then.
        $owner = User::factory()->owner()->create();
        $inviter = User::factory()->owner()->create();
        $this->assertTrue(Gate::forUser($inviter)->allows('invite', [User::class, UserRole::Owner]));

        app(ChangeRole::class)($owner, $inviter, UserRole::Administrator);

        $this->assertFalse(Gate::forUser($inviter->fresh())->allows('invite', [User::class, UserRole::Owner]));
    }

    // An administrator cannot change the role, email, password, two-factor
    // or disabled state of an owner, or reset anything of an owner's.

    public function test_an_administrator_cannot_change_an_owners_role(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertFalse(Gate::forUser($admin)->allows('changeRole', [$owner, UserRole::Editor]));
        $this->assertFalse(Gate::forUser($admin)->allows('changeRole', [$owner, UserRole::Owner]));
    }

    public function test_nobody_can_change_another_persons_email_password_or_two_factor(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertFalse(Gate::forUser($admin)->allows('updateAccount', $owner));
        $this->assertFalse(Gate::forUser($owner)->allows('updateAccount', $admin));
        $this->assertTrue(Gate::forUser($owner)->allows('updateAccount', $owner));
        $this->assertTrue(Gate::forUser($admin)->allows('updateAccount', $admin));
    }

    public function test_the_account_pages_only_ever_change_the_person_signed_in(): void
    {
        $owner = User::factory()->owner()->create(['email' => 'owner@example.com']);
        $admin = User::factory()->administrator()->create();

        // There is no address that names another person: the profile, email
        // and password routes act on $request->user() alone. An attempt to
        // smuggle another person's id is ignored.
        $this->actingAs($admin)
            ->patch(route('profile.update'), ['id' => $owner->id, 'name' => 'Renamed', 'email' => 'admin-new@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $admin->fresh()?->name);
        $this->assertNotSame('Renamed', $owner->fresh()?->name);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('account-email.store'), ['id' => $owner->id, 'email' => 'admin-new@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('owner@example.com', $owner->fresh()?->email);
        $this->assertNull($owner->fresh()?->pending_email);
        $this->assertSame('admin-new@example.com', $admin->fresh()?->pending_email);
    }

    public function test_an_administrator_cannot_disable_an_owner(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(DisablePerson::class)($admin, $owner));

        $this->assertFalse($owner->fresh()?->isDisabled());
    }

    public function test_an_administrator_cannot_re_enable_an_owner(): void
    {
        User::factory()->owner()->create();
        $disabledOwner = User::factory()->owner()->disabled()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(EnablePerson::class)($admin, $disabledOwner));

        $this->assertTrue($disabledOwner->fresh()?->isDisabled());
    }

    public function test_only_an_owner_can_reset_someones_two_factor(): void
    {
        $owner = User::factory()->owner()->create();
        $otherOwner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        $this->assertFalse(Gate::forUser($admin)->allows('resetTwoFactor', $owner));
        $this->assertFalse(Gate::forUser($admin)->allows('resetTwoFactor', $editor));
        $this->assertFalse(Gate::forUser($editor)->allows('resetTwoFactor', $admin));
        $this->assertTrue(Gate::forUser($owner)->allows('resetTwoFactor', $admin));
        $this->assertTrue(Gate::forUser($owner)->allows('resetTwoFactor', $otherOwner));
        $this->assertFalse(Gate::forUser($owner)->allows('resetTwoFactor', $owner), 'Your own is managed under My account.');
    }

    // An administrator cannot raise anyone, themselves included, above
    // administrator.

    public function test_an_administrator_cannot_raise_themselves_to_owner(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(ChangeRole::class)($admin, $admin, UserRole::Owner));

        $this->assertSame(UserRole::Administrator, $admin->fresh()?->studioRole());
    }

    public function test_an_administrator_can_raise_an_editor_to_administrator_but_no_further(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        $this->assertRefused(fn () => app(ChangeRole::class)($admin, $editor, UserRole::Owner));

        app(ChangeRole::class)($admin, $editor, UserRole::Administrator);
        $this->assertSame(UserRole::Administrator, $editor->fresh()?->studioRole());
    }

    // The last owner cannot be removed, disabled or demoted, by anyone,
    // including themselves.

    public function test_the_last_owner_cannot_demote_themselves(): void
    {
        $owner = User::factory()->owner()->create();

        foreach ([UserRole::Administrator, UserRole::Editor] as $role) {
            $this->assertRefused(fn () => app(ChangeRole::class)($owner, $owner, $role));
        }

        $this->assertSame(UserRole::Owner, $owner->fresh()?->studioRole());
    }

    public function test_a_disabled_owner_does_not_count_towards_keeping_an_owner(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->disabled()->create();

        $this->assertRefused(fn () => app(ChangeRole::class)($owner, $owner, UserRole::Administrator));

        $this->assertSame(UserRole::Owner, $owner->fresh()?->studioRole());
    }

    public function test_an_owner_can_step_down_while_another_enabled_owner_remains(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();

        app(ChangeRole::class)($owner, $owner, UserRole::Administrator);

        $this->assertSame(UserRole::Administrator, $owner->fresh()?->studioRole());
    }

    public function test_the_last_owner_cannot_be_disabled_by_anyone(): void
    {
        $owner = User::factory()->owner()->create();
        $disabledOwner = User::factory()->owner()->disabled()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(DisablePerson::class)($owner, $owner));
        $this->assertRefused(fn () => app(DisablePerson::class)($admin, $owner));
        $this->assertRefused(fn () => app(DisablePerson::class)($disabledOwner, $owner));

        $this->assertFalse($owner->fresh()?->isDisabled());
    }

    public function test_the_last_owner_cannot_be_removed(): void
    {
        $owner = User::factory()->owner()->create();

        // No route deletes a person (ProfileUpdateTest proves the starter
        // kit's "delete account" is gone); the model refuses as well.
        try {
            $owner->delete();
            $this->fail('The last owner was deleted.');
        } catch (LogicException) {
            $this->assertNotNull($owner->fresh());
        }
    }

    public function test_two_owners_cannot_each_demote_the_other_and_leave_none(): void
    {
        $a = User::factory()->owner()->create();
        $b = User::factory()->owner()->create();

        // Both requests were loaded while both were owners. The first wins;
        // the second is checked against the state the first left behind.
        $staleA = User::query()->findOrFail($a->id);
        $staleA->load('roles');
        $staleB = User::query()->findOrFail($b->id);
        $staleB->load('roles');

        app(ChangeRole::class)($staleA, $staleB, UserRole::Administrator);
        $this->assertRefused(fn () => app(ChangeRole::class)($staleB, $staleA, UserRole::Administrator));

        $this->assertSame(1, User::query()->enabledOwners()->count());
        $this->assertSame(UserRole::Owner, $a->fresh()?->studioRole());
    }

    public function test_two_owners_cannot_each_disable_the_other_and_leave_none(): void
    {
        $a = User::factory()->owner()->create();
        $b = User::factory()->owner()->create();
        $staleB = User::query()->findOrFail($b->id);

        app(DisablePerson::class)($a, $b);
        $this->assertRefused(fn () => app(DisablePerson::class)($staleB, $a));

        $this->assertSame(1, User::query()->enabledOwners()->count());
    }

    /**
     * Every action that changes people takes the people lock first, inside
     * its transaction: roles, disabling and enabling, inviting, sending an
     * invitation again, cancelling one, accepting one, resetting two-factor
     * sign-in and sending a set-up link.
     */
    public function test_every_change_to_people_takes_the_people_lock_first_inside_a_transaction(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();

        $actions = [
            'change a role' => function () use ($owner): Closure {
                $admin = User::factory()->administrator()->create();

                return fn () => app(ChangeRole::class)($owner, $admin, UserRole::Editor);
            },
            'disable' => function () use ($owner): Closure {
                $editor = User::factory()->editor()->create();

                return fn () => app(DisablePerson::class)($owner, $editor);
            },
            'enable' => function () use ($owner): Closure {
                $editor = User::factory()->editor()->disabled()->create();

                return fn () => app(EnablePerson::class)($owner, $editor);
            },
            'invite' => fn (): Closure => fn () => app(InvitePerson::class)($owner, 'Ada', 'invite-'.Str::random(8).'@example.com', UserRole::Editor),
            'send an invitation again' => function () use ($owner): Closure {
                $invitation = Invitation::factory()->withToken(LinkToken::generate())->create(['invited_by' => $owner->id]);

                return fn () => app(ResendInvitation::class)($owner, $invitation);
            },
            'cancel an invitation' => function () use ($owner): Closure {
                $invitation = Invitation::factory()->withToken(LinkToken::generate())->create(['invited_by' => $owner->id]);

                return fn () => app(CancelInvitation::class)($owner, $invitation);
            },
            'accept an invitation' => function () use ($owner): Closure {
                $token = LinkToken::generate();
                Invitation::factory()->withToken($token)->create(['invited_by' => $owner->id]);
                $hash = LinkToken::hash($token);

                return fn () => app(AcceptInvitation::class)($hash, 'a-long-enough-password');
            },
            'reset two-factor sign-in' => function () use ($owner): Closure {
                $editor = User::factory()->editor()->create();

                return fn () => app(ResetTwoFactor::class)($owner, $editor);
            },
            'send a set-up link' => function () use ($owner): Closure {
                $editor = User::factory()->editor()->withoutTwoFactor()->create();

                return fn () => app(SendSetUpLink::class)($owner, $editor);
            },
        ];

        foreach ($actions as $name => $prepare) {
            $action = $prepare();

            $queries = [];
            DB::listen(function ($query) use (&$queries): void {
                $queries[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
            });
            $outerLevel = DB::transactionLevel();

            $action();

            $inside = array_values(array_filter($queries, fn (array $q): bool => $q['level'] > $outerLevel));
            $this->assertNotEmpty($inside, "{$name}: nothing was done inside a transaction.");
            $this->assertStringContainsString('from `roles`', $inside[0]['sql'], "{$name}: the first thing done in the transaction was not the lock.");
            $this->assertStringContainsString('for update', $inside[0]['sql'], "{$name}: the owner role row was read without a lock.");

            // Stop listening: the next action is measured on its own.
            DB::getEventDispatcher()?->forget(QueryExecuted::class);
        }
    }

    // Nobody can disable themselves.

    public function test_nobody_can_disable_themselves(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(DisablePerson::class)($owner, $owner));
        $this->assertRefused(fn () => app(DisablePerson::class)($admin, $admin));

        $this->assertFalse($owner->fresh()?->isDisabled());
        $this->assertFalse($admin->fresh()?->isDisabled());
    }

    // Editors, disabled people and people with no role manage nobody.

    public function test_those_without_the_people_permission_can_change_nobody(): void
    {
        User::factory()->owner()->create();
        $target = User::factory()->editor()->create();
        $disabledTarget = User::factory()->editor()->disabled()->create();

        $actors = [
            User::factory()->editor()->create(),
            User::factory()->administrator()->disabled()->create(),
            User::factory()->create(),
        ];

        foreach ($actors as $actor) {
            $this->assertRefused(fn () => app(ChangeRole::class)($actor, $target, UserRole::Administrator));
            $this->assertRefused(fn () => app(DisablePerson::class)($actor, $target));
            $this->assertRefused(fn () => app(EnablePerson::class)($actor, $disabledTarget));
            $this->assertFalse(Gate::forUser($actor)->allows('invite', [User::class, UserRole::Editor]));
        }

        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    // What an administrator may do, and that each change is logged.

    public function test_an_administrator_manages_editors_and_administrators_and_each_change_is_logged(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $other = User::factory()->administrator()->create();

        app(ChangeRole::class)($admin, $other, UserRole::Editor);
        app(DisablePerson::class)($admin, $other);
        app(EnablePerson::class)($admin, $other);

        $other->refresh();
        $this->assertSame(UserRole::Editor, $other->studioRole());
        $this->assertFalse($other->isDisabled());

        $log = ActivityLogEntry::query()->orderBy('id')->get();
        $this->assertSame(
            [ActivityAction::RoleChanged, ActivityAction::PersonDisabled, ActivityAction::PersonEnabled],
            $log->pluck('action')->all(),
        );
        $this->assertTrue($log->every(fn (ActivityLogEntry $entry) => $entry->user_id === $admin->id
            && $entry->subject_type === 'User' && $entry->subject_id === $other->id));
        $this->assertStringContainsString('Administrator to Editor', $log[0]->summary);
    }

    public function test_a_refused_change_writes_nothing(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        $this->assertRefused(fn () => app(ChangeRole::class)($admin, $owner, UserRole::Editor));
        $this->assertRefused(fn () => app(DisablePerson::class)($admin, $owner));

        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    private function assertRefused(callable $change): void
    {
        try {
            $change();
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The change was allowed.');
    }
}
