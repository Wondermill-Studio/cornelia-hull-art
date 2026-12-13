<?php

namespace Tests\Feature\Studio;

use App\Http\Middleware\ConfirmSubmissions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A studio form believes a success only when the answer confirms it
 * (App\Http\Middleware\ConfirmSubmissions, resources/js/lib/submission.ts):
 * the cookie `submission` comes back holding the id the form sent, and only
 * when the request was carried out.
 */
class ConfirmSubmissionsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $settings = ['theme' => 'morning-mist', 'home_headline' => 'Quiet things'];

    public function test_a_carried_out_request_is_confirmed_with_its_own_id(): void
    {
        $this->actingAs(User::factory()->administrator()->create());
        $id = (string) Str::uuid();

        $response = $this->withHeader(ConfirmSubmissions::HEADER, $id)
            ->put('/studio/site-settings', $this->settings)
            ->assertRedirect('/studio/site-settings')
            ->assertSessionHasNoErrors();

        $cookie = $response->getCookie(ConfirmSubmissions::COOKIE, decrypt: false);
        $this->assertNotNull($cookie);
        $this->assertSame($id, $cookie->getValue(), 'Readable by the page: not encrypted.');
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('/', $cookie->getPath());
        $this->assertLessThanOrEqual(now()->addMinute()->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_refused_request_is_not_confirmed(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->from('/studio/site-settings')
            ->put('/studio/site-settings', ['theme' => 'morning-mist', 'contact_email' => 'not an address'])
            ->assertSessionHasErrors('contact_email')
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);
    }

    public function test_a_request_stopped_on_the_way_is_not_confirmed(): void
    {
        // Not allowed: a redirect or refusal from a middleware, before the
        // controller.
        $this->actingAs(User::factory()->editor()->create());

        $this->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->put('/studio/site-settings', $this->settings)
            ->assertForbidden()
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);

        // A password to confirm first: People asks for one, with a redirect.
        $this->actingAs(User::factory()->owner()->create());

        $this->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->post('/studio/people/invitations', ['name' => 'Ann', 'email' => 'ann@example.com', 'role' => 'editor'])
            ->assertRedirect(route('password.confirm'))
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);
    }

    public function test_only_a_change_that_names_an_id_is_confirmed(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->put('/studio/site-settings', $this->settings)
            ->assertRedirect()
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);

        $this->withHeader(ConfirmSubmissions::HEADER, 'not-an-id')
            ->put('/studio/site-settings', $this->settings)
            ->assertRedirect()
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);

        $this->withHeader(ConfirmSubmissions::HEADER, (string) Str::uuid())
            ->get('/studio/site-settings')
            ->assertOk()
            ->assertCookieMissing(ConfirmSubmissions::COOKIE);
    }
}
