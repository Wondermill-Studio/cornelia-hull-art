<?php

namespace Tests\Feature\People;

use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\ActivityLogEntry;
use App\Models\Invitation;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\SetUpYourSignIn;
use App\Notifications\TwoFactorWasReset;
use App\Security\SetUpLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The People screen (work package 11): what it shows each person who may
 * open it, and that every action on it goes through UserPolicy, never on
 * oneself, and answers a refusal in words without changing anything.
 *
 * Route protection (People permission, fresh authentication, every route
 * walked as every role) is in tests/Feature/Access/StudioRouteAccessTest.php;
 * each ownership rule, through the actions, in OwnershipProtectionTest.
 */
class PeopleScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    // What the screen shows.

    public function test_an_owner_sees_everyone_with_their_role_state_and_two_factor(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'A Owner']);
        $admin = User::factory()->administrator()->create(['name' => 'B Admin']);
        $editor = User::factory()->editor()->withoutTwoFactor()->create(['name' => 'C Editor']);
        $disabled = User::factory()->editor()->disabled()->create(['name' => 'D Disabled']);
        SetUpLinks::issue($editor);
        Invitation::factory()->create(['name' => 'E Invited', 'invited_by' => $owner->id]);

        $this->screenAs($owner)->assertInertia(fn (Assert $page) => $page
            ->component('studio/people')
            ->has('people', 4)
            ->where('people.0.name', 'A Owner')
            ->where('people.0.isYou', true)
            ->where('people.0.note', 'This is you. You can change your own account under My account.')
            ->where('people.0.roles', [])
            ->where('people.0.disable', null)
            ->where('people.0.resetTwoFactor', null)
            ->where('people.1.roleLabel', 'Administrator')
            ->where('people.1.twoFactor', true)
            ->where('people.1.roles', [['value' => 'owner', 'label' => 'Owner'], ['value' => 'editor', 'label' => 'Editor']])
            ->where('people.1.disable', ['allowed' => true, 'reason' => null])
            ->where('people.1.resetTwoFactor', ['allowed' => true, 'reason' => null])
            ->where('people.2.twoFactor', false)
            ->where('people.2.setUpLink.expired', false)
            ->where('people.2.sendSetUpLink', ['allowed' => true, 'reason' => null])
            ->where('people.3.disabled', true)
            ->where('people.3.enable', ['allowed' => true, 'reason' => null])
            ->where('people.3.disable', null)
            ->has('invitations', 1)
            ->where('invitations.0.name', 'E Invited')
            ->where('invitations.0.resend.allowed', true)
            ->where('inviteRoles', [
                ['value' => 'owner', 'label' => 'Owner'],
                ['value' => 'administrator', 'label' => 'Administrator'],
                ['value' => 'editor', 'label' => 'Editor'],
            ])
            ->where('youAreOwner', true));

        unset($admin, $disabled);
    }

    public function test_an_administrator_sees_no_way_to_touch_an_owner_or_an_administrator(): void
    {
        $owner = User::factory()->owner()->create(['name' => 'A Owner']);
        $admin = User::factory()->administrator()->create(['name' => 'B Admin']);
        User::factory()->editor()->withoutTwoFactor()->create(['name' => 'C Editor']);
        User::factory()->administrator()->withoutTwoFactor()->create(['name' => 'D Other Admin']);
        User::factory()->administrator()->disabled()->create(['name' => 'E Disabled Admin']);
        User::factory()->editor()->disabled()->create(['name' => 'F Disabled Editor']);
        Invitation::factory()->role(UserRole::Owner)->create(['name' => 'G Future Owner', 'invited_by' => $owner->id, 'sent_at' => now()->subMinutes(3)]);
        Invitation::factory()->role(UserRole::Administrator)->create(['name' => 'H Future Admin', 'invited_by' => $owner->id, 'sent_at' => now()->subMinutes(2)]);
        Invitation::factory()->role(UserRole::Editor)->create(['name' => 'I Future Editor', 'invited_by' => $owner->id, 'sent_at' => now()->subMinute()]);

        $nothing = fn (Assert $page, int $row, string $why) => $page
            ->where("people.{$row}.note", $why)
            ->where("people.{$row}.roles", [])
            ->where("people.{$row}.disable", null)
            ->where("people.{$row}.enable", null)
            ->where("people.{$row}.resetTwoFactor", null)
            ->where("people.{$row}.sendSetUpLink", null);

        $this->screenAs($admin)->assertInertia(fn (Assert $page) => $page
            // The owner: nothing, and why.
            ->where('people.0.name', 'A Owner')
            ->tap(fn (Assert $page) => $nothing($page, 0, 'Only an owner can change an owner.'))
            // Herself: nothing.
            ->where('people.1.isYou', true)
            ->where('people.1.roles', [])
            // An editor: disable, but no role to give her (an administrator
            // could only make her an editor), no reset, no set-up link.
            ->where('people.2.name', 'C Editor')
            ->where('people.2.note', null)
            ->where('people.2.roles', [])
            ->where('people.2.roleReason', 'Only an owner can change someone’s role.')
            ->where('people.2.disable', ['allowed' => true, 'reason' => null])
            ->where('people.2.resetTwoFactor', ['allowed' => false, 'reason' => 'Only an owner can reset someone’s second step.'])
            ->where('people.2.sendSetUpLink', ['allowed' => false, 'reason' => 'Only an owner can send a set-up link.'])
            // Other administrators, enabled or not: nothing, and why.
            ->where('people.3.name', 'D Other Admin')
            ->tap(fn (Assert $page) => $nothing($page, 3, 'Only an owner can change an administrator.'))
            ->where('people.4.name', 'E Disabled Admin')
            ->tap(fn (Assert $page) => $nothing($page, 4, 'Only an owner can change an administrator.'))
            // A disabled editor: may be turned back on.
            ->where('people.5.name', 'F Disabled Editor')
            ->where('people.5.enable', ['allowed' => true, 'reason' => null])
            // Invitations to be an owner or an administrator: hands off.
            ->where('invitations.0.name', 'I Future Editor')
            ->where('invitations.0.resend.allowed', true)
            ->where('invitations.0.cancel.allowed', true)
            ->where('invitations.1.name', 'H Future Admin')
            ->where('invitations.1.resend', ['allowed' => false, 'reason' => 'Only an owner can change an invitation to be an administrator.'])
            ->where('invitations.1.cancel', ['allowed' => false, 'reason' => 'Only an owner can change an invitation to be an administrator.'])
            ->where('invitations.2.name', 'G Future Owner')
            ->where('invitations.2.resend.allowed', false)
            ->where('invitations.2.cancel', ['allowed' => false, 'reason' => 'Only an owner can change an invitation to be an owner.'])
            // Only editors in the invite form.
            ->where('inviteRoles', [['value' => 'editor', 'label' => 'Editor']])
            ->where('youAreOwner', false));
    }

    public function test_the_screen_carries_no_token_or_hash(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->withoutTwoFactor()->create();
        $link = SetUpLinks::issue($editor);
        $invitation = Invitation::factory()->create(['invited_by' => $owner->id]);

        $content = (string) $this->screenAs($owner)->getContent();

        $this->assertStringNotContainsString(basename($link), $content);
        $this->assertStringNotContainsString('token_hash', $content);
        $this->assertStringNotContainsString((string) $invitation->token_hash, $content);
        $this->assertStringNotContainsString((string) DB::table('set_up_links')->value('token_hash'), $content);
    }

    // Actions, through the screen's routes.

    public function test_an_owner_changes_a_role_and_it_is_logged(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        $this->actAs($owner, 'put', route('studio.people.role', $editor), ['role' => 'administrator'])
            ->assertSessionHasNoErrors();

        $this->assertSame(UserRole::Administrator, $editor->fresh()?->studioRole());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::RoleChanged)->where('user_id', $owner->id)->count());
    }

    public function test_an_administrator_cannot_promote_anyone_or_change_an_owner(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        $this->actAs($admin, 'put', route('studio.people.role', $editor), ['role' => 'owner'])
            ->assertSessionHasErrors(['person' => 'Only an owner can change someone’s role.']);
        $this->actAs($admin, 'put', route('studio.people.role', $editor), ['role' => 'administrator'])
            ->assertSessionHasErrors(['person' => 'Only an owner can change someone’s role.']);
        $this->actAs($admin, 'put', route('studio.people.role', $owner), ['role' => 'editor'])
            ->assertSessionHasErrors(['person' => 'Only an owner can change an owner.']);
        $this->actAs($admin, 'post', route('studio.people.disable', $owner))
            ->assertSessionHasErrors(['person' => 'Only an owner can change an owner.']);
        $this->actAs($admin, 'post', route('studio.people.reset-two-factor', $owner))
            ->assertSessionHasErrors('person');
        $this->actAs($admin, 'post', route('studio.people.reset-two-factor', $editor))
            ->assertSessionHasErrors('person');

        $this->assertSame(UserRole::Editor, $editor->fresh()?->studioRole());
        $this->assertSame(UserRole::Owner, $owner->fresh()?->studioRole());
        $this->assertFalse($owner->fresh()?->isDisabled());
        $this->assertTrue($owner->fresh()?->hasSecondFactor());
        $this->assertTrue($editor->fresh()?->hasSecondFactor());
        $this->assertSame(0, ActivityLogEntry::query()->count());
        Notification::assertNothingSent();
    }

    /**
     * Every People route an administrator might aim at another
     * administrator: each refused in words, nothing changed, nothing logged,
     * nothing sent.
     */
    public function test_an_administrator_cannot_act_on_another_administrator_through_any_route(): void
    {
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $other = User::factory()->administrator()->withoutTwoFactor()->create();
        $disabled = User::factory()->administrator()->disabled()->create();
        $withFactor = User::factory()->administrator()->create();

        $attempts = [
            ['put', route('studio.people.role', $other), ['role' => 'editor']],
            ['put', route('studio.people.role', $other), ['role' => 'administrator']],
            ['post', route('studio.people.disable', $other), []],
            ['post', route('studio.people.enable', $disabled), []],
            ['post', route('studio.people.reset-two-factor', $withFactor), []],
            ['post', route('studio.people.set-up-link', $other), []],
        ];

        $before = [
            DB::table('users')->orderBy('id')->get()->toJson(),
            DB::table('model_has_roles')->orderBy('model_id')->get()->toJson(),
        ];

        foreach ($attempts as [$method, $url, $data]) {
            $this->actAs($admin, $method, $url, $data)
                ->assertSessionHasErrors(['person' => 'Only an owner can change an administrator.']);
        }

        $this->assertSame($before, [
            DB::table('users')->orderBy('id')->get()->toJson(),
            DB::table('model_has_roles')->orderBy('model_id')->get()->toJson(),
        ]);
        $this->assertSame(0, DB::table('set_up_links')->count());
        $this->assertSame(0, ActivityLogEntry::query()->count());
        Notification::assertNothingSent();
    }

    public function test_nobody_acts_on_themselves_here(): void
    {
        $owner = User::factory()->owner()->create();
        User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();

        foreach ([$owner, $admin] as $actor) {
            $this->actAs($actor, 'put', route('studio.people.role', $actor), ['role' => 'editor'])
                ->assertSessionHasErrors(['person' => 'This is you. You can change your own account under My account.']);
            $this->actAs($actor, 'post', route('studio.people.disable', $actor))->assertSessionHasErrors('person');
            $this->actAs($actor, 'post', route('studio.people.reset-two-factor', $actor))->assertSessionHasErrors('person');
            $this->actAs($actor, 'post', route('studio.people.set-up-link', $actor))->assertSessionHasErrors('person');
        }

        // An administrator cannot raise herself, either.
        $this->actAs($admin, 'put', route('studio.people.role', $admin), ['role' => 'owner'])->assertSessionHasErrors('person');

        $this->assertSame(UserRole::Owner, $owner->fresh()?->studioRole());
        $this->assertSame(UserRole::Administrator, $admin->fresh()?->studioRole());
        $this->assertSame(0, ActivityLogEntry::query()->count());
    }

    public function test_the_last_owner_cannot_be_demoted_or_disabled_through_the_screen(): void
    {
        $owner = User::factory()->owner()->create();
        $other = User::factory()->owner()->create();

        // Each may change the other, but never so that no owner is left.
        $this->actAs($owner, 'put', route('studio.people.role', $other), ['role' => 'administrator'])->assertSessionHasNoErrors();
        $this->actAs($other, 'put', route('studio.people.role', $owner), ['role' => 'administrator'])->assertSessionHasErrors('person');
        $this->actAs($other, 'post', route('studio.people.disable', $owner))->assertSessionHasErrors('person');

        $this->assertSame(1, User::query()->enabledOwners()->count());
    }

    public function test_disable_ends_their_sessions_and_enable_lets_them_back(): void
    {
        config(['session.driver' => 'database']);
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();
        TrustedDevice::factory()->for($editor)->create();
        DB::table('sessions')->insert([
            'id' => 'editors-session', 'user_id' => $editor->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'x', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);

        $this->actAs($admin, 'post', route('studio.people.disable', $editor))->assertSessionHasNoErrors();

        $this->assertTrue($editor->fresh()?->isDisabled());
        $this->assertDatabaseMissing('sessions', ['id' => 'editors-session']);
        $this->assertSame(0, TrustedDevice::query()->count());

        $this->actAs($admin, 'post', route('studio.people.enable', $editor))->assertSessionHasNoErrors();
        $this->assertFalse($editor->fresh()?->isDisabled());

        $this->assertSame(
            [ActivityAction::PersonDisabled, ActivityAction::PersonEnabled],
            ActivityLogEntry::query()->whereIn('action', [ActivityAction::PersonDisabled, ActivityAction::PersonEnabled])->orderBy('id')->pluck('action')->all(),
        );
        unset($owner);
    }

    public function test_an_owner_resets_two_factor_from_the_screen_and_she_is_emailed_the_link(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        $this->actAs($owner, 'post', route('studio.people.reset-two-factor', $editor))->assertSessionHasNoErrors();

        $this->assertFalse($editor->fresh()?->hasSecondFactor());
        Notification::assertSentTo($editor, TwoFactorWasReset::class);
        $this->assertSame(1, DB::table('set_up_links')->where('user_id', $editor->id)->count());
        $this->assertSame(1, ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorReset)->count());
    }

    public function test_an_owner_sends_a_new_set_up_link_from_the_screen(): void
    {
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->withoutTwoFactor()->create();
        $withFactor = User::factory()->editor()->create();

        $this->actAs($owner, 'post', route('studio.people.set-up-link', $editor))->assertSessionHasNoErrors();
        Notification::assertSentTo($editor, SetUpYourSignIn::class);

        $this->actAs($owner, 'post', route('studio.people.set-up-link', $withFactor))
            ->assertSessionHasErrors(['person' => 'Their second step is already set up. To start again, reset it.']);
        Notification::assertNotSentTo($withFactor, SetUpYourSignIn::class);
    }

    public function test_an_editor_cannot_open_people_or_do_anything_there(): void
    {
        User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();
        $other = User::factory()->editor()->create();

        $this->screenAs($editor)->assertForbidden();
        $this->actAs($editor, 'put', route('studio.people.role', $other), ['role' => 'administrator'])->assertForbidden();
        $this->actAs($editor, 'post', route('studio.people.disable', $other))->assertForbidden();

        $this->assertSame(UserRole::Editor, $other->fresh()?->studioRole());
        $this->assertFalse($other->fresh()?->isDisabled());
    }

    private function screenAs(User $user): TestResponse
    {
        return $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('studio.people'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function actAs(User $user, string $method, string $url, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->from(route('studio.people'))
            ->{$method}($url, $data);
    }
}
