<?php

namespace App\Enums;

/**
 * The three studio roles (decision D-063). A person holds at most one.
 * The owner holds the owner role; Cornelia is an administrator.
 */
enum UserRole: string
{
    case Owner = 'owner';
    case Administrator = 'administrator';
    case Editor = 'editor';

    /**
     * What the role may do (plan section 9 table). Owner and administrator
     * hold the same permissions; what only an owner may do is decided by
     * App\Policies\UserPolicy, not by a permission.
     *
     * @return list<StudioPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner, self::Administrator => StudioPermission::cases(),
            self::Editor => [
                StudioPermission::UseStudio,
                StudioPermission::ManageArtwork,
                StudioPermission::ManagePages,
            ],
        };
    }

    /**
     * Higher is more powerful. Used to stop anyone raising a person above
     * their own level.
     */
    public function rank(): int
    {
        return match ($this) {
            self::Owner => 3,
            self::Administrator => 2,
            self::Editor => 1,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Administrator => 'Administrator',
            self::Editor => 'Editor',
        };
    }
}
