<?php

namespace App\Support;

use App\Enums\StudioPermission;
use App\Enums\UserRole;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates the studio's roles and permissions and gives each role exactly the
 * permissions UserRole lists. Idempotent: run by RolesAndPermissionsSeeder
 * (db:seed), by studio:create-owner and by the user factory, and safe to run
 * on a live site at every deploy. It never creates or changes a person.
 */
final class StudioRoles
{
    public const GUARD = 'web';

    public static function sync(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (StudioPermission::cases() as $permission) {
            Permission::findOrCreate($permission->value, self::GUARD);
        }

        foreach (UserRole::cases() as $role) {
            Role::findOrCreate($role->value, self::GUARD)->syncPermissions(
                array_map(fn (StudioPermission $permission) => $permission->value, $role->permissions()),
            );
        }

        $registrar->forgetCachedPermissions();
    }

    /**
     * Sync only if the roles are missing; cheap enough to call before every
     * role assignment.
     */
    public static function ensure(): void
    {
        if (Role::query()->where('guard_name', self::GUARD)->count() < count(UserRole::cases())) {
            self::sync();
        }
    }
}
