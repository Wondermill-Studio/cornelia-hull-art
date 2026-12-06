<?php

namespace Tests\Feature\People;

use App\Actions\People\InvitePerson;
use App\Actions\People\ResendInvitation;
use App\Enums\UserRole;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationToStudio;
use App\Security\LinkToken;
use App\Security\OpenedLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Follow-up security review: after the rewording, every link that cannot be
 * used still gets the very same answers (open, show, accept): status,
 * redirect, component, props and headers. And opening answers a good token
 * exactly as a bad one.
 */
class PeopleUnusableLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_unusable_case_is_answered_identically(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $spare = User::factory()->owner()->create();

        $cases = [
            'nothing opened' => fn () => null,
            'malformed' => fn () => 'not-a-token',
            'unknown' => fn () => LinkToken::generate(),
            'expired' => function () use ($owner) {
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->expired()->create(['invited_by' => $owner->id]);

                return $t;
            },
            'cancelled' => function () use ($owner) {
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->create(['invited_by' => $owner->id, 'cancelled_at' => now()]);

                return $t;
            },
            'used' => function () use ($owner) {
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->create(['invited_by' => $owner->id, 'accepted_at' => now()]);

                return $t;
            },
            'replaced by sending again' => function () use ($owner) {
                $t = LinkToken::generate();
                $inv = Invitation::factory()->withToken($t)->create(['invited_by' => $owner->id]);
                app(ResendInvitation::class)($owner, $inv);

                return $t;
            },
            'inviter now only an administrator' => function () {
                $inviter = User::factory()->owner()->create();
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->role(UserRole::Administrator)->create(['invited_by' => $inviter->id]);
                $inviter->syncRoles(['administrator']);

                return $t;
            },
            'inviter disabled' => function () {
                $inviter = User::factory()->owner()->create(['disabled_at' => now()]);
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->create(['invited_by' => $inviter->id]);

                return $t;
            },
            'address taken' => function () use ($owner) {
                $t = LinkToken::generate();
                $inv = Invitation::factory()->withToken($t)->create(['invited_by' => $owner->id]);
                User::factory()->create(['email' => $inv->email]);

                return $t;
            },
            'opened over an hour ago' => function () use ($owner) {
                $t = LinkToken::generate();
                Invitation::factory()->withToken($t)->create(['invited_by' => $owner->id]);

                return [$t, 'late'];
            },
        ];

        $answers = [];

        foreach ($cases as $name => $make) {
            Auth::forgetGuards();
            $this->flushSession();
            $made = $make();
            [$token, $late] = is_array($made) ? $made : [$made, false];

            if ($token !== null) {
                $open = $this->get(route('invitation.open', ['token' => $token]));
                $answers['open'][$name] = $this->shape($open);
            }
            if ($late) {
                $this->travel(OpenedLink::MINUTES + 1)->minutes();
            }
            $answers['show'][$name] = $this->shape($this->get(route('invitation.show')));
            $answers['accept'][$name] = $this->shape($this->post(route('invitation.accept'), ['password' => 'a-long-password-1', 'password_confirmation' => 'a-long-password-1', 'role' => 'owner', 'email' => 'x@example.com']));
            if ($late) {
                $this->travelBack();
            }
        }

        // A good token opens exactly as the bad ones.
        Auth::forgetGuards();
        $this->flushSession();
        app(InvitePerson::class)($owner, 'Good', 'good@example.com', UserRole::Editor);
        $good = null;
        Notification::assertSentOnDemand(InvitationToStudio::class, function (InvitationToStudio $n) use (&$good): bool {
            $good = $n->link;

            return true;
        });
        $answers['open']['good'] = $this->shape($this->get((string) $good));

        foreach ($answers as $step => $byCase) {
            $this->assertCount(1, array_unique(array_map('json_encode', $byCase)), "The {$step} answers differ:\n".json_encode($byCase, JSON_PRETTY_PRINT));
        }
        $this->assertSame(1, User::query()->where('email', 'like', '%@example.com')->where('email', '!=', 'good@example.com')->whereDoesntHave('roles')->count(), 'Only the "address taken" account exists without a role.');
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(TestResponse $response): array
    {
        $headers = collect($response->headers->all())
            ->except(['date', 'set-cookie', 'x-inertia-version', 'x-ratelimit-remaining', 'retry-after', 'x-ratelimit-reset'])
            ->map(fn ($v) => $v)
            ->all();
        ksort($headers);
        $page = $response->baseResponse->getStatusCode() === 200 ? $response->viewData('page') : null;

        return [
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'component' => $page['component'] ?? null,
            'props' => $page === null ? null : array_keys($page['props']),
            'page-specific props' => $page === null ? null : collect($page['props'])->except(['name', 'auth', 'sidebarOpen', 'flash', 'errors', 'appearance', 'csrf', 'quote', 'site', 'permissions'])->all(),
            'headers' => $headers,
        ];
    }
}
