<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakesPasskeyVerification;
use Tests\TestCase;

/**
 * "Fresh authentication" (plan section 9, "Accounts"): a password or passkey
 * confirmed within the last 15 minutes before People.
 */
class FreshAuthenticationTest extends TestCase
{
    use FakesPasskeyVerification, RefreshDatabase;

    public function test_the_confirmation_window_is_fifteen_minutes(): void
    {
        $this->assertSame(900, (int) config('auth.password_timeout'));
    }

    public function test_people_asks_for_the_password_again_after_fifteen_minutes(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time() - 890])
            ->get(route('studio.people'))
            ->assertOk();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time() - 910])
            ->get(route('studio.people'))
            ->assertRedirect(route('password.confirm'));
    }

    public function test_confirming_the_password_opens_people(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->get(route('studio.people'))->assertRedirect(route('password.confirm'));

        $this->post(route('password.confirm.store'), ['password' => 'password'])
            ->assertRedirect(route('studio.people'));

        $this->get(route('studio.people'))->assertOk();
    }

    public function test_confirming_with_a_passkey_opens_people_the_same_way(): void
    {
        $owner = User::factory()->owner()->create();
        $this->passkeyVerifiesAs($owner);

        $this->actingAs($owner)->get(route('studio.people'))->assertRedirect(route('password.confirm'));

        $this->postJson(route('passkey.confirm'), $this->passkeyAssertion())->assertOk();

        $this->get(route('studio.people'))->assertOk();
    }

    public function test_someone_elses_passkey_does_not_confirm(): void
    {
        $owner = User::factory()->owner()->create();
        $this->passkeyVerifiesAs(User::factory()->owner()->create());

        $this->actingAs($owner)
            ->postJson(route('passkey.confirm'), $this->passkeyAssertion())
            ->assertUnprocessable();

        $this->get(route('studio.people'))->assertRedirect(route('password.confirm'));
    }
}
