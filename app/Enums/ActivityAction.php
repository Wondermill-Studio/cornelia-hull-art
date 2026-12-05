<?php

namespace App\Enums;

/**
 * What the activity log can record (plan section 9, "Elsewhere"). The subject
 * says what it was done to; the action says only what was done.
 */
enum ActivityAction: string
{
    case Created = 'created';
    case Published = 'published';
    case Unpublished = 'unpublished';
    case Trashed = 'trashed';
    case Restored = 'restored';
    case PhotoRemoved = 'photo_removed';
    case PhotoReplaced = 'photo_replaced';
    case SettingsChanged = 'settings_changed';
    case PersonInvited = 'person_invited';
    case PersonDisabled = 'person_disabled';
    case PersonEnabled = 'person_enabled';
    case RoleChanged = 'role_changed';
    case TwoFactorReset = 'two_factor_reset';
    case DeviceTrusted = 'device_trusted';
    case DeviceRevoked = 'device_revoked';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::Published => 'Put on the site',
            self::Unpublished => 'Took off the site',
            self::Trashed => 'Moved to trash',
            self::Restored => 'Restored',
            self::PhotoRemoved => 'Removed a photo',
            self::PhotoReplaced => 'Replaced a photo',
            self::SettingsChanged => 'Changed site settings',
            self::PersonInvited => 'Invited a person',
            self::PersonDisabled => 'Disabled a person',
            self::PersonEnabled => 'Re-enabled a person',
            self::RoleChanged => 'Changed a role',
            self::TwoFactorReset => 'Reset two-factor sign-in',
            self::DeviceTrusted => 'Trusted a device',
            self::DeviceRevoked => 'Revoked a trusted device',
        };
    }
}
