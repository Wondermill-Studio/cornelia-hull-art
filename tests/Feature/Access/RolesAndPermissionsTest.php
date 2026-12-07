<?php

namespace Tests\Feature\Access;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\StudioRoles;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_the_three_roles_and_eight_permissions_and_no_people(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertEqualsCanonicalizing(['owner', 'administrator', 'editor'], Role::query()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(
            ['use-studio', 'manage-artwork', 'manage-pages', 'manage-site-settings', 'manage-people', 'view-activity', 'manage-inquiries', 'manage-orders'],
            Permission::query()->pluck('name')->all(),
        );
        $this->assertSame(0, User::query()->count());
    }

    public function test_each_role_holds_exactly_the_permissions_of_the_plan(): void
    {
        StudioRoles::sync();

        $this->assertEqualsCanonicalizing(
            array_map(fn (StudioPermission $p) => $p->value, StudioPermission::cases()),
            Role::findByName('owner')->permissions->pluck('name')->all(),
        );
        $this->assertEqualsCanonicalizing(
            array_map(fn (StudioPermission $p) => $p->value, StudioPermission::cases()),
            Role::findByName('administrator')->permissions->pluck('name')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['use-studio', 'manage-artwork', 'manage-pages'],
            Role::findByName('editor')->permissions->pluck('name')->all(),
        );
    }

    public function test_syncing_again_changes_nothing_and_repairs_drift(): void
    {
        StudioRoles::sync();
        $editor = User::factory()->editor()->create();

        // Someone gave editors a permission by hand.
        Role::findByName('editor')->givePermissionTo('manage-people');
        StudioRoles::sync();
        StudioRoles::sync();

        $this->assertSame(3, Role::query()->count());
        $this->assertSame(8, Permission::query()->count());
        $this->assertFalse($editor->fresh()?->holds(StudioPermission::ManagePeople));
        $this->assertSame(UserRole::Editor, $editor->fresh()?->studioRole());
    }

    public function test_the_full_database_seeder_includes_the_roles(): void
    {
        $this->seed();

        $this->assertSame(3, Role::query()->count());
        $this->assertSame(0, User::query()->count());
    }

    public function test_a_disabled_person_holds_no_permission(): void
    {
        $user = User::factory()->owner()->disabled()->create();

        // Through every door spatie/laravel-permission offers, including
        // the Gate hook PermissionMiddleware relies on.
        foreach (StudioPermission::cases() as $permission) {
            $this->assertFalse($user->holds($permission));
            $this->assertFalse($user->can($permission->value));
            $this->assertFalse($user->hasAnyPermission($permission->value));
            $this->assertFalse($user->checkPermissionTo($permission->value));
        }

        $enabled = User::factory()->owner()->create();
        $this->assertTrue($enabled->can(StudioPermission::ManagePeople->value));
    }
}
