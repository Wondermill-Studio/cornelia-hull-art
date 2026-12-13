<?php

namespace App\Enums;

/**
 * The named permissions of the studio (plan section 9, "Roles"). Every
 * studio route names one of these. Roles are bundles of them; see UserRole.
 *
 * Anything touching an owner or ownership is deliberately not a permission:
 * it is decided by App\Policies\UserPolicy from the actor's role and the
 * target's role, so it cannot be granted by editing a role's permissions.
 */
enum StudioPermission: string
{
    case UseStudio = 'use-studio';
    case ManageArtwork = 'manage-artwork';
    case ManagePages = 'manage-pages';
    case ManageSiteSettings = 'manage-site-settings';
    case ManagePeople = 'manage-people';
    case ViewActivity = 'view-activity';
    case ManageInquiries = 'manage-inquiries';
    // Orders, and the requests and quotes that lead to them: everything
    // that holds a buyer's details (D-164). Series are artwork.
    case ManageOrders = 'manage-orders';

    /**
     * The key the front end receives this permission under.
     */
    public function key(): string
    {
        return match ($this) {
            self::UseStudio => 'useStudio',
            self::ManageArtwork => 'manageArtwork',
            self::ManagePages => 'managePages',
            self::ManageSiteSettings => 'manageSiteSettings',
            self::ManagePeople => 'managePeople',
            self::ViewActivity => 'viewActivity',
            self::ManageInquiries => 'manageInquiries',
            self::ManageOrders => 'manageOrders',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::UseStudio => 'Use the studio',
            self::ManageArtwork => 'Artwork and prints',
            self::ManagePages => 'Pages',
            self::ManageSiteSettings => 'Site settings',
            self::ManagePeople => 'People',
            self::ViewActivity => 'Activity',
            self::ManageInquiries => 'Messages from visitors',
            self::ManageOrders => 'Orders, requests and quotes',
        };
    }
}
