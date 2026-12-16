<?php

namespace Tests\Feature\Access;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureCanUseStudio;
use App\Http\Middleware\EnsureSecondFactor;
use App\Http\Middleware\SignOutDisabledAccounts;
use App\Models\Artwork;
use App\Models\Category;
use App\Models\Inquiry;
use App\Models\Invitation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Page;
use App\Models\Photograph;
use App\Models\PieceRequest;
use App\Models\Series;
use App\Models\Shipment;
use App\Models\Subject;
use App\Models\TrustedDevice;
use App\Models\User;
use Database\Factories\PhotographFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Tests\TestCase;

/**
 * The acceptance evidence for "every studio route names the permission it
 * needs" (plan section 9). It reads the routes from the router, so a route
 * added later is walked too, and it fails for any route under /studio that
 * names no permission or that it does not know how to call.
 *
 * Adding a studio route: give it ->middleware(PermissionMiddleware::using(StudioPermission::...)).
 * If its address has parameters, add how to fill them to PARAMETERS; if it
 * changes something, add a payload that would succeed to PAYLOADS.
 */
class StudioRouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The single expectations table: for each permission, which roles hold
     * it. Written out here, not read from App\Enums\UserRole, so that a
     * change to the roles has to be made in both places on purpose (plan
     * section 9, "Roles").
     */
    private const ALLOWED = [
        'use-studio' => ['owner', 'administrator', 'editor'],
        'manage-artwork' => ['owner', 'administrator', 'editor'],
        'manage-pages' => ['owner', 'administrator', 'editor'],
        'manage-site-settings' => ['owner', 'administrator'],
        'manage-people' => ['owner', 'administrator'],
        'view-activity' => ['owner', 'administrator'],
        'manage-inquiries' => ['owner', 'administrator'],
        'manage-orders' => ['owner', 'administrator'],
    ];

    /**
     * Route parameters, by route name: for each parameter, the kind of
     * record that fills it (made by record()). A studio route with a
     * parameter not listed here fails the test.
     *
     * @var array<string, array<string, string>>
     */
    private const PARAMETERS = [
        'studio.pages.edit' => ['page' => 'page'],
        'studio.pages.save' => ['page' => 'page'],
        'studio.pages.publish' => ['page' => 'page'],
        'studio.pages.unpublish' => ['page' => 'page'],
        'studio.pages.discard' => ['page' => 'page'],
        'studio.pages.move-to-trash' => ['page' => 'page'],
        'studio.pages.restore' => ['page' => 'trashed page'],
        'studio.site-settings.subjects.update' => ['subject' => 'subject'],
        'studio.site-settings.subjects.move' => ['subject' => 'subject'],
        'studio.site-settings.subjects.destroy' => ['subject' => 'subject'],
        'studio.site-settings.subjects.restore' => ['subject' => 'trashed subject'],
        'studio.site-settings.collections.update' => ['collection' => 'collection'],
        'studio.site-settings.collections.move' => ['collection' => 'collection'],
        'studio.site-settings.collections.home-page' => ['collection' => 'collection'],
        'studio.site-settings.collections.covers' => ['collection' => 'collection'],
        'studio.site-settings.collections.cover' => ['collection' => 'collection'],
        'studio.artwork.collection-cover.show' => ['artwork' => 'artwork'],
        'studio.artwork.collection-cover.update' => ['artwork' => 'artwork'],
        'studio.site-settings.collections.destroy' => ['collection' => 'collection'],
        'studio.site-settings.collections.restore' => ['collection' => 'trashed collection'],
        'trusted-devices.destroy' => ['device' => 'trusted device'],
        'studio.people.invitations.resend' => ['invitation' => 'invitation'],
        'studio.people.invitations.cancel' => ['invitation' => 'invitation'],
        'studio.people.role' => ['person' => 'person'],
        'studio.people.disable' => ['person' => 'person'],
        'studio.people.enable' => ['person' => 'disabled person'],
        'studio.people.reset-two-factor' => ['person' => 'person'],
        'studio.people.set-up-link' => ['person' => 'person without a second factor'],
        'studio.artwork.edit' => ['artwork' => 'artwork'],
        'studio.artwork.wizard' => ['artwork' => 'artwork'],
        'studio.artwork.save' => ['artwork' => 'artwork'],
        'studio.artwork.publish' => ['artwork' => 'artwork'],
        'studio.artwork.unpublish' => ['artwork' => 'artwork'],
        'studio.artwork.archive' => ['artwork' => 'artwork'],
        'studio.artwork.discard' => ['artwork' => 'artwork'],
        'studio.artwork.move-to-trash' => ['artwork' => 'artwork'],
        'studio.artwork.restore' => ['artwork' => 'trashed artwork'],
        'studio.artwork.photos.index' => ['artwork' => 'artwork'],
        'studio.artwork.photos.ticket' => ['artwork' => 'artwork'],
        'studio.artwork.photos.show' => ['artwork' => 'artwork', 'photo' => 'artwork photo'],
        'studio.artwork.photos.try-again' => ['artwork' => 'artwork', 'photo' => 'artwork photo'],
        'studio.artwork.photos.source' => ['artwork' => 'artwork', 'photo' => 'artwork photo'],
        'studio.artwork.photos.size' => ['artwork' => 'artwork', 'photo' => 'artwork photo', 'size' => '=full'],
        'studio.artwork.thumbnail.show' => ['artwork' => 'artwork'],
        'studio.artwork.thumbnail.try-again' => ['artwork' => 'artwork'],
        'studio.series.edit' => ['series' => 'series'],
        'studio.series.save' => ['series' => 'series'],
        'studio.series.publish' => ['series' => 'series'],
        'studio.series.unpublish' => ['series' => 'series'],
        'studio.series.archive' => ['series' => 'series'],
        'studio.series.discard' => ['series' => 'series'],
        'studio.series.move' => ['series' => 'series'],
        'studio.series.move-to-trash' => ['series' => 'series'],
        'studio.series.restore' => ['series' => 'trashed series'],
        'studio.series.photos.index' => ['series' => 'series'],
        'studio.series.photos.ticket' => ['series' => 'series'],
        'studio.series.photos.show' => ['series' => 'series', 'photo' => 'series photo'],
        'studio.series.photos.try-again' => ['series' => 'series', 'photo' => 'series photo'],
        'studio.series.photos.source' => ['series' => 'series', 'photo' => 'series photo'],
        'studio.series.photos.size' => ['series' => 'series', 'photo' => 'series photo', 'size' => '=full'],
        'studio.pages.photos.index' => ['page' => 'page'],
        'studio.pages.photos.ticket' => ['page' => 'page'],
        'studio.pages.photos.show' => ['page' => 'page', 'photo' => 'page photo'],
        'studio.pages.photos.try-again' => ['page' => 'page', 'photo' => 'page photo'],
        'studio.pages.photos.source' => ['page' => 'page', 'photo' => 'page photo'],
        'studio.pages.photos.size' => ['page' => 'page', 'photo' => 'page photo', 'size' => '=full'],
        'studio.inquiries.show' => ['inquiry' => 'inquiry'],
        'studio.inquiries.handled' => ['inquiry' => 'inquiry'],
        'studio.inquiries.waiting' => ['inquiry' => 'handled inquiry'],
        'studio.requests.show' => ['request' => 'request'],
        'studio.requests.note' => ['request' => 'request'],
        'studio.requests.quote.save' => ['request' => 'request'],
        'studio.requests.quote.discard' => ['request' => 'request'],
        'studio.requests.quote.send' => ['request' => 'request'],
        'studio.requests.quote.withdraw' => ['request' => 'request'],
        'studio.requests.quote.invite' => ['request' => 'request'],
        'studio.requests.decline' => ['request' => 'request'],
        'studio.requests.close' => ['request' => 'request'],
        'studio.requests.reopen' => ['request' => 'request'],
        'studio.orders.show' => ['order' => 'order'],
        'studio.orders.send' => ['order' => 'order'],
        'studio.orders.unsend' => ['order' => 'order', 'shipment' => 'shipment'],
        'studio.orders.cancel' => ['order' => 'order'],
        'studio.orders.end' => ['order' => 'order'],
        'studio.orders.check' => ['order' => 'order'],
        'studio.orders.settle' => ['order' => 'order'],
        'studio.orders.note' => ['order' => 'order'],
        'studio.orders.items.decline' => ['order' => 'order', 'item' => 'order item'],
        'studio.orders.items.undecline' => ['order' => 'order', 'item' => 'order item'],
        'studio.orders.items.put-back' => ['order' => 'order', 'item' => 'order item'],
    ];

    /** @var array<string, Model> */
    private array $records = [];

    /**
     * For routes that change something: a body that would succeed for a
     * person allowed to use the route, so a refusal proves the middleware
     * stopped it, not the validation. (Changing a role is the owner's alone:
     * an administrator passes the middleware and is then refused by
     * UserPolicy, which OwnershipProtectionTest and PeopleScreenTest prove.)
     *
     * @var array<string, array<string, mixed>>
     */
    private const PAYLOADS = [
        'studio.requests.note' => ['note' => 'A note', 'was' => null],
        'studio.requests.quote.save' => ['title' => 'A heron', 'description' => 'On a stone', 'price' => '100', 'shipping' => '10', 'valid_until' => '2099-01-01'],
        'studio.requests.decline' => ['message' => 'Not this year'],
        'studio.orders.send' => ['items' => [1], 'tell_buyer' => false],
        'studio.orders.end' => ['reason' => 'No payment page was ever made', 'understood' => true],
        'studio.orders.settle' => ['done' => 'Looked at it with the provider'],
        'studio.orders.note' => ['note' => 'A note', 'was' => null],
        'profile.update' => ['name' => 'Changed Name', 'email' => 'changed@example.com'],
        'account-email.store' => ['email' => 'changed@example.com'],
        'user-password.update' => [
            'current_password' => 'password',
            'password' => 'a-new-password-1',
            'password_confirmation' => 'a-new-password-1',
        ],
        'studio.pages.save' => [
            'save_id' => '5f0c2b0e-8d1c-4a59-9a77-1f0a2f9c3b11',
            'lock_version' => 0,
            'values' => ['title' => 'Changed by a refused request', 'intro' => 'Changed', 'body' => '<p>Changed</p>', 'meta_description' => 'Changed', 'pictures' => [], 'removed_pictures' => []],
        ],
        'studio.pages.publish' => ['lock_version' => 0],
        'studio.pages.unpublish' => ['lock_version' => 0],
        'studio.pages.discard' => ['lock_version' => 0],
        'studio.site-settings.update' => ['theme' => 'blue-hour', 'home_headline' => 'Changed', 'home_text' => 'Changed', 'contact_email' => 'changed@example.com'],
        'studio.site-settings.subjects.store' => ['name' => 'Changed by a refused request'],
        'studio.site-settings.subjects.update' => ['name' => 'Changed by a refused request'],
        'studio.site-settings.subjects.move' => ['direction' => 'down'],
        'studio.site-settings.collections.store' => ['name' => 'Changed by a refused request'],
        'studio.site-settings.collections.update' => ['name' => 'Changed by a refused request'],
        'studio.site-settings.collections.move' => ['direction' => 'down'],
        'studio.site-settings.collections.home-page' => ['shown' => false],
        'studio.site-settings.collections.cover' => ['artwork' => null],
        'studio.artwork.collection-cover.update' => ['collection' => 1, 'seen' => null],
        'studio.people.invitations.store' => ['name' => 'Invited By A Refused Request', 'email' => 'refused-invite@example.com', 'role' => 'editor'],
        'studio.people.role' => ['role' => 'administrator'],
        'studio.artwork.store' => ['step' => 'about'],
        'studio.artwork.save' => [
            'save_id' => '7d6a3c1e-2b4f-4e8a-9c11-3f5e7a9b0d22',
            'lock_version' => 0,
            'values' => [
                'photos' => [], 'removed_photos' => [], 'title' => 'Changed by a refused request',
                'category_id' => null, 'subjects' => [], 'summary' => 'Changed', 'year' => '', 'medium' => '',
                'support' => '', 'dimensions' => '', 'description' => '', 'availability' => 'not_for_sale',
                'price' => '', 'prints' => [['id' => null, 'label' => 'A4', 'price' => '45', 'stock' => '']],
                'is_featured' => true, 'private_note' => 'Changed',
            ],
        ],
        'studio.artwork.publish' => ['lock_version' => 0],
        'studio.artwork.unpublish' => ['lock_version' => 0],
        'studio.artwork.archive' => ['lock_version' => 0],
        'studio.artwork.discard' => ['lock_version' => 0],
        'studio.artwork.photos.ticket' => ['upload_id' => '0b8f3d2a-6c1e-4f7a-9d55-2e4b7c9a1f30', 'file_name' => 'a.jpg', 'byte_size' => 1000],
        'studio.pages.photos.ticket' => ['upload_id' => '0b8f3d2a-6c1e-4f7a-9d55-2e4b7c9a1f30', 'file_name' => 'a.jpg', 'byte_size' => 1000],
        'studio.series.save' => [
            'save_id' => '7d6a3c1e-2b4f-4e8a-9c11-3f5e7a9b0d23',
            'lock_version' => 0,
            'values' => [
                'photos' => [], 'removed_photos' => [], 'title' => 'Changed by a refused request', 'summary' => 'Changed',
                'description' => '', 'styles' => [['id' => null, 'label' => 'Changed', 'price' => '', 'photos' => []]],
                'order_mode' => 'direct', 'price' => '85', 'lead_time' => 'Changed', 'accepts_notes' => false, 'note_prompt' => 'Changed',
            ],
        ],
        'studio.series.publish' => ['lock_version' => 0],
        'studio.series.unpublish' => ['lock_version' => 0],
        'studio.series.archive' => ['lock_version' => 0],
        'studio.series.discard' => ['lock_version' => 0],
        'studio.series.move' => ['direction' => 'down'],
        'studio.series.photos.ticket' => ['upload_id' => '0b8f3d2a-6c1e-4f7a-9d55-2e4b7c9a1f30', 'file_name' => 'a.jpg', 'byte_size' => 1000],
    ];

    private const ROLES = ['owner', 'administrator', 'editor'];

    protected function setUp(): void
    {
        parent::setUp();

        // The photo routes touch the photo disks: never the real ones.
        foreach (['originals', 'derivatives', 'public', 'temp'] as $disk) {
            Storage::fake((string) config("photos.disks.{$disk}"));
        }
    }

    public function test_the_router_has_the_studio_routes_this_test_expects_to_find(): void
    {
        $uris = $this->studioRoutes()->map(fn (RoutingRoute $route) => $route->uri())->all();

        foreach (['studio', 'studio/artwork', 'studio/pages', 'studio/reference', 'studio/account',
            'studio/account/profile', 'studio/account/password', 'studio/account/two-factor',
            'studio/account/passkeys', 'studio/account/appearance', 'studio/site-settings',
            'studio/people', 'studio/activity', 'studio/pages/{page}/edit', 'studio/pages/{page}',
            'studio/pages/{page}/publish', 'studio/pages/{page}/unpublish', 'studio/pages/{page}/restore',
            'studio/pages/trash', 'studio/pages/about', 'studio/session',
            'studio/signed-in-again', 'studio/site-settings/subjects', 'studio/site-settings/subjects/{subject}',
            'studio/site-settings/subjects/{subject}/move', 'studio/site-settings/subjects/{subject}/restore',
            'studio/site-settings/collections', 'studio/site-settings/collections/{collection}',
            'studio/site-settings/collections/{collection}/move', 'studio/site-settings/collections/{collection}/restore',
            'studio/secure-your-account', 'studio/account/email', 'studio/account/trusted-devices',
            'studio/account/trusted-devices/{device}', 'studio/people/invitations',
            'studio/people/invitations/{invitation}', 'studio/people/invitations/{invitation}/resend',
            'studio/people/{person}/role', 'studio/people/{person}/disable', 'studio/people/{person}/enable',
            'studio/people/{person}/reset-two-factor', 'studio/people/{person}/set-up-link',
            'studio/artwork/{artwork}/photos', 'studio/artwork/{artwork}/photos/tickets',
            'studio/artwork/{artwork}/photos/{photo}/source', 'studio/artwork/{artwork}/photos/{photo}/sizes/{size}',
            'studio/pages/{page}/photos', 'studio/pages/{page}/photos/{photo}/try-again',
            'studio/artwork/add', 'studio/artwork/{artwork}', 'studio/artwork/{artwork}/edit', 'studio/artwork/{artwork}/add',
            'studio/artwork/{artwork}/publish', 'studio/artwork/{artwork}/unpublish', 'studio/artwork/{artwork}/archive',
            'studio/artwork/{artwork}/discard', 'studio/artwork/{artwork}/restore',
            'studio/made-to-order', 'studio/made-to-order/{series}', 'studio/made-to-order/{series}/edit',
            'studio/made-to-order/{series}/publish', 'studio/made-to-order/{series}/unpublish',
            'studio/made-to-order/{series}/archive', 'studio/made-to-order/{series}/discard',
            'studio/made-to-order/{series}/move', 'studio/made-to-order/{series}/restore',
            'studio/made-to-order/{series}/photos', 'studio/made-to-order/{series}/photos/tickets',
            'studio/made-to-order/{series}/photos/{photo}/source', 'studio/made-to-order/{series}/photos/{photo}/sizes/{size}',
            'studio/made-to-order/{series}/photos/{photo}/try-again',
            'studio/messages', 'studio/messages/{inquiry}', 'studio/messages/{inquiry}/answered',
            'studio/messages/{inquiry}/not-answered',
            'studio/orders', 'studio/orders/{order}', 'studio/orders/{order}/sent', 'studio/orders/{order}/parcels/{shipment}',
            'studio/orders/{order}/cancel', 'studio/orders/{order}/end', 'studio/orders/{order}/check',
            'studio/orders/{order}/settled', 'studio/orders/{order}/note',
            'studio/orders/{order}/items/{item}/will-not-be-sent', 'studio/orders/{order}/items/{item}/will-be-sent',
            'studio/orders/{order}/items/{item}/back-on-sale',
            'studio/requests', 'studio/requests/{request}', 'studio/requests/{request}/note', 'studio/requests/{request}/quote',
            'studio/requests/{request}/quote/send', 'studio/requests/{request}/quote/withdraw',
            'studio/requests/{request}/decline', 'studio/requests/{request}/close', 'studio/requests/{request}/reopen'] as $expected) {
            $this->assertContains($expected, $uris);
        }
    }

    public function test_every_studio_route_is_in_the_studio_group_and_names_exactly_one_permission(): void
    {
        $this->assertSame(EnsureCanUseStudio::class, app(Kernel::class)->getMiddlewareAliases()['studio'] ?? null);

        foreach ($this->studioRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            $label = implode('|', $route->methods()).' /'.$route->uri();

            foreach (['auth', SignOutDisabledAccounts::class, 'verified', 'studio', EnsureSecondFactor::class] as $required) {
                $this->assertContains($required, $middleware, "{$label} is missing the studio group's [{$required}] middleware.");
            }

            $permissions = $this->permissionsNamedBy($route);

            $this->assertCount(
                1,
                $permissions,
                "{$label} must name exactly one permission with PermissionMiddleware::using(StudioPermission::...); it names ".
                ($permissions === [] ? 'none' : implode(', ', $permissions)).'.',
            );
            $this->assertNotNull(StudioPermission::tryFrom($permissions[0]), "{$label} names an unknown permission [{$permissions[0]}].");
            $this->assertArrayHasKey($permissions[0], self::ALLOWED, "Add [{$permissions[0]}] to the expectations table.");

            foreach ($route->parameterNames() as $parameter) {
                $this->assertArrayHasKey(
                    $parameter,
                    self::PARAMETERS[$route->getName()] ?? [],
                    "{$label} has the parameter [{$parameter}]; add how to fill it to StudioRouteAccessTest::PARAMETERS.",
                );
            }
        }
    }

    public function test_the_expectations_table_matches_the_roles_the_application_defines(): void
    {
        foreach (StudioPermission::cases() as $permission) {
            $this->assertArrayHasKey($permission->value, self::ALLOWED);
        }

        foreach (self::ROLES as $role) {
            $user = User::factory()->withRole(UserRole::from($role))->create();

            foreach (self::ALLOWED as $permission => $roles) {
                $this->assertSame(
                    in_array($role, $roles, true),
                    $user->holds(StudioPermission::from($permission)),
                    "{$role} / {$permission}",
                );
            }
        }
    }

    public function test_every_studio_page_answers_each_role_as_the_table_says(): void
    {
        $actors = $this->actors();
        $checked = 0;

        foreach ($this->studioRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $permission = $this->permissionsNamedBy($route)[0];
            $url = $this->urlFor($route);

            foreach ($actors as $name => $user) {
                $response = $this->requestAs($user, 'get', $url);
                $this->assertOutcome($name, $permission, $response, "GET {$url} as {$name}", $route);
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_studio_routes_that_change_something_refuse_everyone_not_allowed_without_doing_anything(): void
    {
        $actors = $this->actors();
        $checked = 0;

        foreach ($this->studioRoutes() as $route) {
            $permission = $this->permissionsNamedBy($route)[0];
            $url = $this->urlFor($route);

            foreach (array_diff($route->methods(), ['GET', 'HEAD']) as $method) {
                foreach ($actors as $name => $user) {
                    if ($this->allowed($name, $permission)) {
                        continue;
                    }

                    $before = $this->snapshot();

                    $response = $this->requestAs($user, strtolower($method), $url, self::PAYLOADS[$route->getName()] ?? []);

                    $this->assertOutcome($name, $permission, $response, "{$method} {$url} as {$name}", $route);
                    $this->assertSame($before, $this->snapshot(), "{$method} {$url} as {$name} changed the database.");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function test_people_still_asks_for_a_fresh_password_from_those_allowed_in(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->get('/studio/people')->assertRedirect(route('password.confirm'));
    }

    /**
     * Every People route, page and action alike, asks those allowed in for a
     * fresh password or passkey (D-088), and changes nothing without one.
     */
    public function test_every_people_route_needs_fresh_authentication_and_does_nothing_without_it(): void
    {
        $routes = $this->studioRoutes()->filter(fn (RoutingRoute $route) => str_starts_with($route->uri(), 'studio/people'));
        $this->assertGreaterThanOrEqual(9, $routes->count());

        foreach (['owner', 'administrator'] as $role) {
            $actor = User::factory()->withRole(UserRole::from($role))->create();

            foreach ($routes as $route) {
                $this->assertContains('password.confirm', $route->gatherMiddleware(), "/{$route->uri()} does not ask for a fresh password.");
                $url = $this->urlFor($route);

                foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                    $before = $this->snapshot();
                    $this->app['auth']->forgetGuards();
                    $this->flushSession();

                    $this->actingAs($actor)
                        ->withSession(['auth.password_confirmed_at' => time() - 901])
                        ->{strtolower($method)}($url, self::PAYLOADS[$route->getName()] ?? [])
                        ->assertRedirect(route('password.confirm'));

                    $this->assertSame($before, $this->snapshot(), "{$method} {$url} as {$role} changed something without a fresh password.");
                }
            }
        }
    }

    /**
     * @return array<string, User|null>
     */
    private function actors(): array
    {
        $actors = [];

        foreach (self::ROLES as $role) {
            $actors[$role] = User::factory()->withRole(UserRole::from($role))->create();
            $actors["disabled {$role}"] = User::factory()->disabled()->withRole(UserRole::from($role))->create();
            // Signed in, but with no second factor yet (D-065).
            $actors["{$role} without a second factor"] = User::factory()->withoutTwoFactor()->withRole(UserRole::from($role))->create();
        }

        $actors['no role'] = User::factory()->create();
        $actors['signed out'] = null;

        return $actors;
    }

    private function allowed(string $actor, string $permission): bool
    {
        return in_array($actor, self::ALLOWED[$permission], true);
    }

    private function assertOutcome(string $actor, string $permission, TestResponse $response, string $label, RoutingRoute $route): void
    {
        if ($actor === 'signed out' || str_starts_with($actor, 'disabled ')) {
            $response->assertRedirect(route('login'));
            $this->assertGuest();

            return;
        }

        if (str_ends_with($actor, ' without a second factor')) {
            if (in_array($route->getName(), EnsureSecondFactor::ALLOWED_ROUTES, true)) {
                $this->assertSame(200, $response->getStatusCode(), "{$label}: the set-up screen must open.");
            } else {
                $this->assertSame(route('studio.secure-account'), $response->headers->get('Location'), "{$label}: expected the set-up screen, got {$response->getStatusCode()}.");
            }

            return;
        }

        if (! $this->allowed($actor, $permission)) {
            $this->assertSame(403, $response->getStatusCode(), "{$label}: expected forbidden, got {$response->getStatusCode()}.");

            return;
        }

        $status = $response->getStatusCode();
        $this->assertTrue($status < 400, "{$label}: expected to be let in, got {$status}.");

        if ($response->isRedirect()) {
            $target = (string) $response->headers->get('Location');
            $this->assertNotSame(route('login'), $target, "{$label}: sent to sign in.");
            $this->assertNotSame(route('password.confirm'), $target, "{$label}: asked to confirm the password.");
            $this->assertNotSame(route('verification.notice'), $target, "{$label}: sent to verify the email.");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function requestAs(?User $user, string $method, string $url, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        if ($user !== null) {
            $this->actingAs($user);
        }

        // A freshly confirmed password, so pages behind password.confirm
        // answer with the permission check rather than the confirm screen.
        return $this->withSession(['auth.password_confirmed_at' => time()])
            ->{$method}($url, $data);
    }

    /**
     * @return Collection<int, RoutingRoute>
     */
    private function studioRoutes(): Collection
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route) => $route->uri() === 'studio' || str_starts_with($route->uri(), 'studio/'))
            ->values();
    }

    /**
     * @return list<string>
     */
    private function permissionsNamedBy(RoutingRoute $route): array
    {
        $prefix = PermissionMiddleware::class.':';
        $permissions = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, $prefix)) {
                $arguments = explode(',', substr($middleware, strlen($prefix)));
                array_push($permissions, ...explode('|', $arguments[0]));
            }
        }

        return array_values(array_unique($permissions));
    }

    private function urlFor(RoutingRoute $route): string
    {
        $uri = '/'.$route->uri();

        foreach (self::PARAMETERS[$route->getName()] ?? [] as $name => $kind) {
            // A kind starting with "=" is the value itself (a photo size's name).
            $value = str_starts_with($kind, '=') ? substr($kind, 1) : (string) $this->record($kind)->getKey();
            $uri = str_replace(['{'.$name.'}', '{'.$name.'?}'], $value, $uri);
        }

        return $uri;
    }

    /**
     * One record of each kind per test, made when a route first needs it.
     */
    private function record(string $kind): Model
    {
        return $this->records[$kind] ??= match ($kind) {
            'page' => Page::factory()->create(),
            'trashed page' => Page::factory()->trashed()->create(),
            'subject' => Subject::factory()->create(),
            'trashed subject' => Subject::factory()->trashed()->create(),
            'collection' => Category::factory()->create(),
            'trashed collection' => Category::factory()->trashed()->create(),
            'trusted device' => TrustedDevice::factory()->create(),
            'invitation' => Invitation::factory()->create(),
            'person' => User::factory()->editor()->create(),
            'disabled person' => User::factory()->editor()->disabled()->create(),
            'person without a second factor' => User::factory()->editor()->withoutTwoFactor()->create(),
            'inquiry' => Inquiry::factory()->create(),
            'handled inquiry' => Inquiry::factory()->handled()->create(),
            // A paid order with one item to send and one parcel, so that
            // every order action would do something for a person allowed.
            'order' => Order::factory()->paid()->withBuyer()->create(),
            'order item' => OrderItem::factory()->for($this->recordOf('order', Order::class))->create(),
            'shipment' => Shipment::factory()->for($this->recordOf('order', Order::class))->create(),
            // Waiting, with a quote written and not sent: every action would do something.
            'request' => PieceRequest::factory()->create(['draft' => ['title' => 'A heron', 'description' => 'On a stone', 'price_cents' => 10000, 'shipping_cents' => 1000, 'lead_time' => null, 'conditions' => null, 'valid_until' => '2099-01-01']]),
            'artwork' => Artwork::factory()->create(),
            'trashed artwork' => Artwork::factory()->trashed()->create(),
            'artwork photo' => $this->photoWithFiles(Photograph::factory()->ready()->for($this->record('artwork'))),
            'page photo' => $this->photoWithFiles(Photograph::factory()->ready()->forPage($this->recordOf('page', Page::class))),
            // Two, so that "move" would change something.
            'series' => Series::factory()->count(2)->create()->firstOrFail(),
            'trashed series' => Series::factory()->trashed()->create(),
            'series photo' => $this->photoWithFiles(Photograph::factory()->ready()->forSeries($this->recordOf('series', Series::class))),
        };
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function recordOf(string $kind, string $class): Model
    {
        $record = $this->record($kind);
        $this->assertInstanceOf($class, $record);

        return $record;
    }

    /**
     * A photograph whose source and sizes exist, on the faked photo disks,
     * so the studio's download routes answer those allowed in.
     *
     * @param  PhotographFactory  $factory
     */
    private function photoWithFiles($factory): Photograph
    {
        $photo = $factory->create();
        Storage::disk((string) config('photos.disks.originals'))->put($photo->source_path, 'not really a photograph');

        foreach (['thumbnail', 'gallery', 'full'] as $size) {
            Storage::disk((string) config('photos.disks.derivatives'))->put("{$photo->id}/{$size}.webp", 'not really a size');
        }

        return $photo;
    }

    /**
     * What a refused request must leave untouched.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        return [
            // Not remember_token: signing a disabled person out replaces it.
            'users' => DB::table('users')->orderBy('id')->get()
                ->map(fn (object $user) => collect((array) $user)->except('remember_token'))->toJson(),
            'roles' => DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->toJson(),
            'activity' => (string) DB::table('activity_log')->count(),
            'pages' => DB::table('pages')->orderBy('id')->get()->toJson(),
            'subjects' => DB::table('subjects')->orderBy('id')->get()->toJson(),
            'collections' => DB::table('categories')->orderBy('id')->get()->toJson(),
            'settings' => DB::table('settings')->orderBy('key')->get()->toJson(),
            'trusted devices' => DB::table('trusted_devices')->orderBy('id')->get()->toJson(),
            'invitations' => DB::table('invitations')->orderBy('id')->get()->toJson(),
            'set-up links' => DB::table('set_up_links')->orderBy('id')->get()->toJson(),
            'passkeys' => DB::table('passkeys')->orderBy('id')->get()->toJson(),
            'artwork' => DB::table('artworks')->orderBy('id')->get()->toJson(),
            'photographs' => DB::table('photographs')->orderBy('id')->get()->toJson(),
            'series' => DB::table('series')->orderBy('id')->get()->toJson(),
            'series styles' => DB::table('series_styles')->orderBy('id')->get()->toJson(),
            'style photographs' => DB::table('photograph_series_style')->orderBy('series_style_id')->orderBy('photograph_id')->get()->toJson(),
            'prints' => DB::table('print_options')->orderBy('id')->get()->toJson(),
            'artwork subjects' => DB::table('artwork_subject')->orderBy('artwork_id')->get()->toJson(),
            'inquiries' => DB::table('inquiries')->orderBy('id')->get()->toJson(),
            'orders' => DB::table('orders')->orderBy('id')->get()->toJson(),
            'order items' => DB::table('order_items')->orderBy('id')->get()->toJson(),
            'shipments' => DB::table('shipments')->orderBy('id')->get()->toJson(),
            'shipment items' => DB::table('order_item_shipment')->orderBy('shipment_id')->get()->toJson(),
            'order emails' => (string) DB::table('order_emails')->count(),
            'reservations' => DB::table('reservations')->orderBy('id')->get()->toJson(),
        ];
    }
}
