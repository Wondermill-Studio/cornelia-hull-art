<?php

namespace Tests\Feature\Access;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The studio's addresses and the page each one renders, including what the
 * menu is told the person may do.
 */
class StudioPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_studio_page_renders_its_component(): void
    {
        $owner = User::factory()->owner()->create();

        $pages = [
            '/studio' => 'studio/home',
            '/studio/artwork' => 'studio/artwork/index',
            '/studio/pages' => 'studio/pages/index',
            '/studio/reference' => 'studio/reference',
            '/studio/account/profile' => 'studio/account/profile',
            '/studio/account/password' => 'studio/account/password',
            '/studio/account/two-factor' => 'studio/account/two-factor',
            '/studio/account/passkeys' => 'studio/account/passkeys',
            '/studio/account/appearance' => 'studio/account/appearance',
            '/studio/site-settings' => 'studio/site-settings',
            '/studio/people' => 'studio/people',
            '/studio/activity' => 'studio/activity',
        ];

        foreach ($pages as $url => $component) {
            $this->actingAs($owner)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->get($url)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
        }

        $this->get('/studio/account')->assertRedirect('/studio/account/profile');
    }

    public function test_the_old_addresses_are_gone(): void
    {
        $owner = User::factory()->owner()->create();

        foreach (['/dashboard', '/settings', '/settings/profile', '/settings/security', '/settings/appearance', '/studio/account/security'] as $url) {
            $this->actingAs($owner)->get($url)->assertNotFound();
        }
    }

    public function test_signing_in_leads_to_the_studio(): void
    {
        $this->assertSame('/studio', config('fortify.home'));
    }

    public function test_the_menu_is_told_the_role_and_permissions_of_each_person(): void
    {
        $expected = [
            'owner' => [true, true, true, true, true, true, true, true],
            'administrator' => [true, true, true, true, true, true, true, true],
            'editor' => [true, true, true, false, false, false, false, false],
        ];
        $keys = ['useStudio', 'manageArtwork', 'managePages', 'manageSiteSettings', 'managePeople', 'viewActivity', 'manageInquiries', 'manageOrders'];

        foreach ($expected as $role => $flags) {
            $user = User::factory()->withRole(UserRole::from($role))->create();

            $this->actingAs($user)
                ->get('/studio')
                ->assertInertia(fn (Assert $page) => $page
                    ->where('auth.role', $role)
                    ->where('auth.roleLabel', UserRole::from($role)->label())
                    ->where('auth.permissions', array_combine($keys, $flags))
                    ->where('auth.user.id', $user->id)
                    ->missing('auth.user.roles')
                    ->missing('auth.user.permissions')
                    ->missing('auth.user.password')
                    ->missing('auth.user.remember_token'),
                );
        }
    }

    public function test_a_visitor_is_told_they_may_do_nothing(): void
    {
        $this->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user', null)
                ->where('auth.role', null)
                ->where('auth.roleLabel', null)
                ->where('auth.permissions', array_fill_keys(
                    ['useStudio', 'manageArtwork', 'managePages', 'manageSiteSettings', 'managePeople', 'viewActivity', 'manageInquiries', 'manageOrders'],
                    false,
                )),
            );
    }
}
