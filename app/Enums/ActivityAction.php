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
    case Hidden = 'hidden';
    case Changed = 'changed';
    case Trashed = 'trashed';
    case Restored = 'restored';
    case PhotoAdded = 'photo_added';
    case PhotoRemoved = 'photo_removed';
    case PhotoRestored = 'photo_restored';
    case PhotoReplaced = 'photo_replaced';
    case SettingsChanged = 'settings_changed';
    case PersonInvited = 'person_invited';
    case InvitationResent = 'invitation_resent';
    case InvitationCancelled = 'invitation_cancelled';
    case InvitationAccepted = 'invitation_accepted';
    case SetUpLinkSent = 'set_up_link_sent';
    case PersonDisabled = 'person_disabled';
    case PersonEnabled = 'person_enabled';
    case RoleChanged = 'role_changed';
    case TwoFactorReset = 'two_factor_reset';
    case DeviceTrusted = 'device_trusted';
    case DeviceRevoked = 'device_revoked';
    case TwoFactorEnabled = 'two_factor_enabled';
    case TwoFactorDisabled = 'two_factor_disabled';
    case RecoveryCodesRegenerated = 'recovery_codes_regenerated';
    case RecoveryCodeUsed = 'recovery_code_used';
    case PasskeyAdded = 'passkey_added';
    case PasskeyRemoved = 'passkey_removed';
    case PasswordChanged = 'password_changed';
    case EmailChangeRequested = 'email_change_requested';
    case EmailChanged = 'email_changed';
    case WrongSignInCode = 'wrong_sign_in_code';
    case SignInPaused = 'sign_in_paused';
    case EmailsHeldBack = 'emails_held_back';
    case InquiryHandled = 'inquiry_handled';
    case InquiryReopened = 'inquiry_reopened';

    // Orders (Phase 5). The summary names the order by its number and
    // never the buyer: no name, no email address, no postal address.
    case OrderSent = 'order_sent';
    case OrderNotSentAfterAll = 'order_not_sent_after_all';
    case OrderCancelled = 'order_cancelled';
    case OrderEnded = 'order_ended';
    case OrderPaymentChecked = 'order_payment_checked';
    case OrderAttentionSettled = 'order_attention_settled';
    case OrderNoteSaved = 'order_note_saved';
    case OrderItemDeclined = 'order_item_declined';
    case OrderItemNotDeclined = 'order_item_not_declined';
    case OrderPutBackOnSale = 'order_put_back_on_sale';
    case OrderBuyerDetailsRemoved = 'order_buyer_details_removed';
    case RequestNoteSaved = 'request_note_saved';
    case RequestDeclined = 'request_declined';
    case RequestClosed = 'request_closed';
    case RequestReopened = 'request_reopened';
    case QuoteDraftSaved = 'quote_draft_saved';
    case QuoteSent = 'quote_sent';
    case QuoteWithdrawn = 'quote_withdrawn';
    case RequesterDetailsRemoved = 'requester_details_removed';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Created',
            self::Published => 'Put on the site',
            self::Unpublished => 'Took off the site',
            self::Hidden => 'Hid from the site',
            self::Changed => 'Saved changes on the site',
            self::Trashed => 'Moved to trash',
            self::Restored => 'Restored',
            self::PhotoAdded => 'Added a photo',
            self::PhotoRemoved => 'Removed a photo',
            self::PhotoRestored => 'Got a removed photo back',
            self::PhotoReplaced => 'Replaced a photo',
            self::SettingsChanged => 'Changed site settings',
            self::PersonInvited => 'Invited a person',
            self::InvitationResent => 'Sent an invitation again',
            self::InvitationCancelled => 'Cancelled an invitation',
            self::InvitationAccepted => 'Joined the studio',
            self::SetUpLinkSent => 'Sent a set-up link',
            self::PersonDisabled => 'Turned off an account',
            self::PersonEnabled => 'Turned an account back on',
            self::RoleChanged => 'Changed a role',
            self::TwoFactorReset => 'Reset someone’s second step',
            self::DeviceTrusted => 'Trusted a device',
            self::DeviceRevoked => 'Stopped trusting a device',
            self::TwoFactorEnabled => 'Set up an authenticator app',
            self::TwoFactorDisabled => 'Turned off the authenticator app',
            self::RecoveryCodesRegenerated => 'Made new recovery codes',
            self::RecoveryCodeUsed => 'Signed in with a recovery code',
            self::PasskeyAdded => 'Added a passkey',
            self::PasskeyRemoved => 'Removed a passkey',
            self::PasswordChanged => 'Changed a password',
            self::EmailChangeRequested => 'Asked to change an email address',
            self::EmailChanged => 'Changed an email address',
            self::WrongSignInCode => 'Typed a wrong sign-in code',
            self::SignInPaused => 'Sign-in paused after too many tries',
            self::EmailsHeldBack => 'Held back emails over the daily limit',
            self::InquiryHandled => 'Marked a message as answered',
            self::InquiryReopened => 'Marked a message as not answered',
            self::OrderSent => 'Marked an order as sent',
            self::OrderNotSentAfterAll => 'Said an order was not sent after all',
            self::OrderCancelled => 'Cancelled an unpaid order',
            self::OrderEnded => 'Ended an unpaid order by hand',
            self::OrderPaymentChecked => 'Checked an order’s payment again',
            self::OrderAttentionSettled => 'Marked an order’s problem as settled',
            self::OrderNoteSaved => 'Changed the private note on an order',
            self::OrderItemDeclined => 'Said an item of an order will not be sent',
            self::OrderItemNotDeclined => 'Said an item of an order will be sent after all',
            self::OrderPutBackOnSale => 'Put something from an order back on sale',
            self::OrderBuyerDetailsRemoved => 'Removed a buyer’s details from an order',
            self::RequestNoteSaved => 'Changed the private note on a request',
            self::RequestDeclined => 'Declined a request',
            self::RequestClosed => 'Closed a request',
            self::RequestReopened => 'Opened a request again',
            self::QuoteDraftSaved => 'Saved a quote that is being written',
            self::QuoteSent => 'Sent a quote to its buyer',
            self::QuoteWithdrawn => 'Withdrew a quote',
            self::RequesterDetailsRemoved => 'Removed a person’s details from a request',
        };
    }
}
