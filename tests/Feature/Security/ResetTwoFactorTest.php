<?php

namespace Tests\Feature\Security;

use App\Actions\Account\ResetTwoFactor;
use App\Enums\ActivityAction;
use App\Models\ActivityLogEntry;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\TwoFactorWasReset;
use App\Security\SetUpLinks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The owner-only "reset two-factor" (plan section 9, "Accounts"), as the
 * domain action the People screen (work package 11) will call.
 */
class ResetTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_resets_someones_two_factor_completely(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $admin->passkeys()->forceCreate(['name' => 'Lost laptop', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        TrustedDevice::factory()->for($admin)->create();

        app(ResetTwoFactor::class)($owner, $admin);

        $fresh = $admin->fresh();
        $this->assertNull($fresh?->two_factor_secret);
        $this->assertNull($fresh?->two_factor_recovery_codes);
        $this->assertNull($fresh?->two_factor_confirmed_at);
        $this->assertSame(0, $fresh?->passkeys()->count());
        $this->assertSame(0, $fresh?->trustedDevices()->count());
        $this->assertFalse($fresh?->hasSecondFactor());

        $entry = ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorReset)->sole();
        $this->assertSame($owner->id, $entry->user_id);
        $this->assertSame($admin->id, $entry->subject_id);
        $this->assertStringContainsString('1 passkey', $entry->summary);

        Notification::assertSentTo($admin, TwoFactorWasReset::class);
        Notification::assertNotSentTo($owner, TwoFactorWasReset::class);
    }

    public function test_after_a_reset_her_password_and_the_emailed_link_lead_only_to_the_set_up_screen(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $editor = User::factory()->editor()->create();

        app(ResetTwoFactor::class)($owner, $editor);

        // The password alone: refused (security review M-5).
        $this->post(route('login.store'), ['email' => $editor->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => SetUpLinks::REFUSED]);
        $this->assertGuest();

        // With the emailed link opened first: in, and held on set-up.
        $link = null;
        Notification::assertSentTo($editor, TwoFactorWasReset::class, function (TwoFactorWasReset $notification) use (&$link): bool {
            $link = $notification->link;

            return true;
        });
        $this->get((string) $link)->assertRedirect(route('login'));
        $this->post(route('login.store'), ['email' => $editor->email, 'password' => 'password'])
            ->assertRedirect(route('studio.home'));
        $this->get(route('studio.home'))->assertRedirect(route('studio.secure-account'));
        $this->get(route('studio.secure-account'))->assertOk();
    }

    public function test_only_an_owner_may_reset_and_never_their_own(): void
    {
        Notification::fake();
        $owner = User::factory()->owner()->create();
        $otherOwner = User::factory()->owner()->create();
        $admin = User::factory()->administrator()->create();
        $otherAdmin = User::factory()->administrator()->create();
        $editor = User::factory()->editor()->create();

        foreach ([[$admin, $editor], [$admin, $owner], [$admin, $otherAdmin], [$editor, $admin], [$owner, $owner]] as [$actor, $target]) {
            $before = $target->fresh()?->two_factor_secret;

            try {
                app(ResetTwoFactor::class)($actor, $target);
                $this->fail("{$actor->name} reset {$target->name}'s two-factor.");
            } catch (AuthorizationException) {
                // expected
            }

            $this->assertSame($before, $target->fresh()?->two_factor_secret);
        }

        $this->assertSame(0, ActivityLogEntry::query()->where('action', ActivityAction::TwoFactorReset)->count());
        Notification::assertNothingSent();

        // An owner may reset another owner's.
        app(ResetTwoFactor::class)($owner, $otherOwner);
        $this->assertFalse($otherOwner->fresh()?->hasSecondFactor());
    }

    public function test_a_disabled_owner_cannot_reset_anyone(): void
    {
        Notification::fake();
        User::factory()->owner()->create();
        $disabledOwner = User::factory()->owner()->disabled()->create();
        $editor = User::factory()->editor()->create();

        $this->expectException(AuthorizationException::class);

        app(ResetTwoFactor::class)($disabledOwner, $editor);
    }
}
