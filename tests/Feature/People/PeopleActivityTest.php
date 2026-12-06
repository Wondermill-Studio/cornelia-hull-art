<?php

namespace Tests\Feature\People;

use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Follow-up security review of People: every action through the routes is
 * logged once, attributed to whoever did it, about the right subject, and
 * no log line carries a link, a token or a hash. Refusals are not logged
 * (recorded as an observation, not asserted as a defect).
 */
class PeopleActivityTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_people_action_is_logged_to_its_actor_without_secrets(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create(['name' => 'Olive Owner']);
        $admin = User::factory()->administrator()->create(['name' => 'Ann Admin']);
        $editor = User::factory()->editor()->create(['name' => 'Eddie Editor']);
        $other = User::factory()->editor()->withoutTwoFactor()->create(['name' => 'Otto Other']);
        DB::table('trusted_devices')->insert(['user_id' => $editor->id, 'token_hash' => hash('sha256', 'x'), 'label' => 'L', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);

        $steps = [
            [$admin, 'post', route('studio.people.invitations.store'), ['name' => 'Ivy', 'email' => 'ivy@example.com', 'role' => 'editor'], ActivityAction::PersonInvited],
            [$admin, 'post', fn () => route('studio.people.invitations.resend', Invitation::query()->latest('id')->first()), [], ActivityAction::InvitationResent],
            [$owner, 'delete', fn () => route('studio.people.invitations.cancel', Invitation::query()->latest('id')->first()), [], ActivityAction::InvitationCancelled],
            [$admin, 'post', route('studio.people.disable', $editor), [], ActivityAction::PersonDisabled],
            [$admin, 'post', route('studio.people.enable', $editor), [], ActivityAction::PersonEnabled],
            [$owner, 'put', route('studio.people.role', $editor), ['role' => 'administrator'], ActivityAction::RoleChanged],
            [$owner, 'post', route('studio.people.reset-two-factor', $editor), [], ActivityAction::TwoFactorReset],
            [$owner, 'post', route('studio.people.set-up-link', $other), [], ActivityAction::SetUpLinkSent],
        ];

        foreach ($steps as [$actor, $method, $url, $data, $action]) {
            $before = ActivityLogEntry::query()->max('id') ?? 0;
            $this->hit($actor, $method, is_callable($url) ? $url() : $url, $data)->assertSessionHasNoErrors();
            $entries = ActivityLogEntry::query()->where('id', '>', $before)->where('action', $action)->get();
            $this->assertCount(1, $entries, "{$action->value} logged ".$entries->count().' times');
            $this->assertSame($actor->id, $entries->first()->user_id, "{$action->value} attributed to the wrong person");
        }

        $all = ActivityLogEntry::query()->get()->toJson();
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z0-9]{64}/', $all, 'A token or hash is in the activity log.');
        $this->assertStringNotContainsString('/invitation/', $all);
        $this->assertStringNotContainsString('/set-up/', $all);

        // The device that disabling forgot is logged, to the administrator who disabled.
        $this->assertSame($admin->id, ActivityLogEntry::query()->where('action', ActivityAction::DeviceRevoked)->where('subject_id', $editor->id)->sole()->user_id);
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
}
