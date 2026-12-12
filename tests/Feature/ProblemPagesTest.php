<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Themes;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * What a person is shown when a request is refused or fails
 * (App\Http\ProblemPages, resources/views/errors; D-163 and the design
 * audit's AU-02): a page in the studio's or the sign-in frame for a studio
 * address she asked to open; the answer left as it is for anything she
 * sent, so the page in the browser keeps her typing and says it in a
 * notice; and plain pages in the site's look where nothing of the
 * application can be counted on.
 */
class ProblemPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_missing_studio_page_is_shown_in_the_studios_frame(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->get('/studio/artwork/999999/edit')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/unavailable')
                ->where('status', 404)
                // The frame's menu needs to know who is looking.
                ->has('auth.user.id')
                ->has('auth.permissions')
            );
    }

    public function test_a_studio_page_her_account_may_not_open_is_shown_in_the_studios_frame(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        $this->get('/studio/people')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page
                ->component('studio/unavailable')
                ->where('status', 403)
                ->has('auth.user.id')
            );
    }

    public function test_a_visit_inside_the_studio_is_answered_with_the_same_page(): void
    {
        $this->actingAs(User::factory()->editor()->create());

        // As the page in her browser asks: with the version it was loaded at.
        $version = $this->get('/studio')->viewData('page')['version'];

        $this->get('/studio/people', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertForbidden()
            ->assertHeader('X-Inertia', 'true')
            ->assertJsonPath('component', 'studio/unavailable')
            ->assertJsonPath('props.status', 403);
    }

    public function test_someone_the_studio_would_not_let_in_is_shown_the_sign_in_frame(): void
    {
        // Signed in, but with no second step yet: the studio's own gate
        // would send her to set one up. A refusal can come before it.
        $this->actingAs(User::factory()->administrator()->withoutTwoFactor()->create());

        $this->get('/studio/artwork/999999/edit')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/unavailable')
                ->where('status', 404)
            );
    }

    public function test_something_she_sent_is_never_answered_with_a_page(): void
    {
        // The page in the browser shows a notice and keeps what she typed
        // (resources/js/lib/visit-problems.ts); a page here would replace it.
        $this->actingAs(User::factory()->editor()->create());

        $response = $this->post('/studio/people/invitations', [], ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertForbidden();

        $this->assertFalse($response->headers->has('X-Inertia'));
    }

    public function test_a_studio_form_sent_after_she_was_signed_out_is_answered_signed_out_not_with_the_sign_in_page(): void
    {
        // The sign-in page would take the place of her page and of what
        // she typed; the notice offers it in a tab of its own instead.
        $response = $this->patch('/studio/account/profile', ['name' => 'A new name'], [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
        ]);

        $response->assertUnauthorized();
        $this->assertFalse($response->headers->has('X-Inertia'));
        $this->assertFalse($response->headers->has('Location'));
    }

    public function test_every_other_request_by_someone_signed_out_still_leads_to_the_sign_in_page(): void
    {
        // A page she asks to open, inside the studio or by its address.
        $this->get('/studio/account/profile')->assertRedirect('/login');
        $this->get('/studio/account/profile', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertRedirect('/login');
        // A form sent without the page's scripts.
        $this->patch('/studio/account/profile', ['name' => 'A new name'])->assertRedirect('/login');
        // Signing out twice.
        $this->post('/logout', [], ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertRedirect();
        // The editors' saves keep their own answer.
        $this->putJson('/studio/pages/1', [])->assertUnauthorized()->assertJsonStructure(['message']);
    }

    public function test_an_answer_in_json_is_left_as_it_is(): void
    {
        $this->actingAs(User::factory()->administrator()->create());

        $this->getJson('/studio/artwork/999999/edit')
            ->assertNotFound()
            ->assertJsonMissingPath('component');
    }

    public function test_not_found_on_the_public_site_is_still_its_own_page(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page->component('site/not-found'));
    }

    public function test_a_form_sent_after_its_session_ended_is_refused_with_a_fresh_form_token(): void
    {
        $this->enforceFormTokens();

        $response = $this->post('/contact', ['name' => 'A visitor'], [
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-XSRF-TOKEN' => 'the token of a session that has ended',
        ]);

        $response->assertStatus(419);
        // Not a page: the form stays in the browser, with what was typed.
        $this->assertFalse($response->headers->has('X-Inertia'));
        // The token of the session as it is now, so sending again works.
        $response->assertCookie('XSRF-TOKEN', session()->token());
    }

    public function test_a_server_error_is_a_plain_page_in_the_sites_look(): void
    {
        config(['app.debug' => false]);
        Route::get('/_test/fails', fn () => throw new RuntimeException('Something private: the reason it failed.'));

        $response = $this->get('/_test/fails')
            ->assertStatus(500)
            ->assertSee('Something went wrong')
            ->assertSee('Please try again in a moment.')
            ->assertSee('Try again')
            ->assertSee('data-theme="'.config('site.default_theme').'"', false)
            // Says nothing of what went wrong, and none of the site's
            // scripts is asked for: only its stylesheets. (The built
            // stylesheet is app-<hash>.css, so a script is told apart by its
            // tag, not by the name of the file.)
            ->assertDontSee('Something private')
            ->assertDontSee('app.tsx', false);

        $this->assertDoesNotMatchRegularExpression('#<script[^>]*\ssrc=#i', (string) $response->getContent());
    }

    public function test_the_plain_pages_wear_the_look_the_visitor_chose(): void
    {
        config(['app.debug' => false]);
        Route::get('/_test/fails', fn () => throw new RuntimeException('It failed.'));

        $this->withUnencryptedCookie(Themes::COOKIE, 'blue-hour')
            ->get('/_test/fails')
            ->assertStatus(500)
            ->assertSee('data-theme="blue-hour"', false)
            ->assertSee('data-scheme="dark"', false);

        // A name that is no theme is not trusted.
        $this->withUnencryptedCookie(Themes::COOKIE, '"><script>alert(1)</script>')
            ->get('/_test/fails')
            ->assertStatus(500)
            ->assertSee('data-theme="'.config('site.default_theme').'"', false)
            ->assertDontSee('alert(1)', false);
    }

    public function test_maintenance_is_a_plain_page_that_offers_to_try_again(): void
    {
        Route::get('/_test/away', fn () => abort(503));

        $this->get('/_test/away?from=a "link"')
            ->assertStatus(503)
            ->assertSee('Back in a little while')
            ->assertSee('Try again')
            // The same address, escaped.
            ->assertSee('href="/_test/away?from=a &quot;link&quot;"', false);
    }

    public function test_a_refusal_outside_the_sites_pages_is_a_plain_page(): void
    {
        // No session here, as for a request that fails before it has one.
        Route::get('/_test/refused', fn () => abort(403));
        Route::get('/_test/often', fn () => abort(429));
        Route::post('/_test/sent', fn () => abort(503));

        $this->get('/_test/refused')->assertForbidden()->assertSee('This page is not open to you');
        $this->get('/_test/often')->assertStatus(429)->assertSee('Too many tries');
        // Nothing is offered that would send a form again by itself.
        $this->post('/_test/sent')->assertStatus(503)->assertSee('Back in a little while')->assertDontSee('Try again');
    }

    /** The form-token check is skipped in tests; this puts it back. */
    private function enforceFormTokens(): void
    {
        $this->app->instance(
            PreventRequestForgery::class,
            new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            },
        );
    }
}
