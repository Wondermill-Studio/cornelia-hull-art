<?php

namespace App\Enums;

/**
 * Why App\Actions\People\RevokeAccess ended a person's sessions and forgot
 * their trusted devices: the rule that fired. Recorded in the activity log
 * with the devices it revoked.
 */
enum RevocationReason: string
{
    case AccountDisabled = 'account_disabled';
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case TwoFactorTurnedOff = 'two_factor_turned_off';
    case TwoFactorReset = 'two_factor_reset';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    case PasskeyRemoved = 'passkey_removed';
    case FirstFactorAdded = 'first_factor_added';
    case EmailChanged = 'email_changed';

    /**
     * In words, after "because": "the password was changed".
     */
    public function label(): string
    {
        return match ($this) {
            self::AccountDisabled => 'the account was turned off',
            self::PasswordChanged => 'the password was changed',
            self::PasswordReset => 'the password was reset by email',
            self::TwoFactorTurnedOff => 'the authenticator app was turned off',
            self::TwoFactorReset => 'the second step of signing in was reset',
            self::RecoveryCodesRegenerated => 'new recovery codes were made',
            self::PasskeyRemoved => 'a passkey was removed',
            self::FirstFactorAdded => 'the second step of signing in was set up',
            self::EmailChanged => 'the email address was changed',
        };
    }
}
