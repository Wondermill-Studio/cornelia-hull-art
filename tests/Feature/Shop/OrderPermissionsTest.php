<?php

namespace Tests\Feature\Shop;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use App\Models\Series;
use App\Models\User;
use App\Support\StudioRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Who may see orders, requests and quotes, which hold buyers' details:
 * owners and administrators only (D-164). A series holds none and is
 * artwork.
 */
class OrderPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_requests_and_quotes_are_for_owners_and_administrators(): void
    {
        $expected = ['owner' => true, 'administrator' => true, 'editor' => false];

        foreach ($expected as $role => $may) {
            $person = User::factory()->withRole(UserRole::from($role))->create();

            $this->assertSame($may, $person->holds(StudioPermission::ManageOrders), $role);
            $this->assertSame($may, $person->can('manage-orders'), $role);
            $this->assertSame($may, in_array(StudioPermission::ManageOrders, UserRole::from($role)->permissions(), true), $role);
        }

        $this->assertFalse(User::factory()->create()->holds(StudioPermission::ManageOrders), 'no role');
        $this->assertFalse(User::factory()->owner()->disabled()->create()->holds(StudioPermission::ManageOrders), 'turned off');

        $this->assertSame('manageOrders', StudioPermission::ManageOrders->key());
        $this->assertSame('Orders, requests and quotes', StudioPermission::ManageOrders->label());
    }

    public function test_an_editor_cannot_be_given_orders_by_editing_the_role_for_long(): void
    {
        $editor = User::factory()->editor()->create();
        Role::findByName('editor')->givePermissionTo('manage-orders');

        StudioRoles::sync();

        $this->assertFalse($editor->fresh()?->holds(StudioPermission::ManageOrders));
    }

    public function test_a_series_is_changed_by_whoever_may_change_artwork(): void
    {
        $series = Series::factory()->create();

        $this->assertSame(StudioPermission::ManageArtwork, $series->photoPermission());
        $this->assertTrue(User::factory()->editor()->create()->holds($series->photoPermission()));

        // A series has nothing of a buyer's for an editor to see.
        foreach (['series', 'series_styles', 'series_options'] as $table) {
            $this->assertSame([], array_values(array_intersect(Schema::getColumnListing($table), ['name', 'email', 'customer_note', 'private_notes'])), $table);
        }
    }

    public function test_the_migration_brings_the_roles_up_to_date_by_itself(): void
    {
        // As after a deploy that ran only `migrate`: nothing was seeded.
        $this->assertSame(1, DB::table('permissions')->where('name', 'manage-orders')->count());

        $granted = DB::table('role_has_permissions')
            ->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
            ->where('permissions.name', 'manage-orders')
            ->pluck('roles.name')->all();

        $this->assertEqualsCanonicalizing(['owner', 'administrator'], $granted);
    }
}
