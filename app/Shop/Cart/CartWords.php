<?php

namespace App\Shop\Cart;

use App\Shop\Checkout\ChangeKind;
use App\Shop\Checkout\LineChange;
use App\Shop\MadeToOrder\CustomerNotes;
use App\Shop\Money;

/**
 * What a visitor is told about her cart, in one place: when a line cannot
 * be ordered as it stands (the cart page reads every line again each time
 * it is shown), and when "Check out" found something changed
 * (App\Shop\Checkout\ChangeKind). Plain and respectful; nothing here says
 * anything about the site that is not public. A piece that is no longer on
 * the site is not named.
 *
 * The wording is the steward's and is to be reviewed with the owner.
 */
final class CartWords
{
    public const NOT_NAMED = 'Something in your cart';

    public const EMPTY_CART = 'Your cart is empty, so there is nothing to check out.';

    public const CART_CHANGED = 'Your cart is not as this page showed it. Please look it over and press “Check out” again.';

    public const TRY_AGAIN = 'The payment page could not be opened just now. Nothing has been charged, and what you chose is being kept for you. Please press “Try again”.';

    public const NOT_COMPLETED = 'That payment was not completed, and nothing was charged. Your cart is still here if you would like to check out again.';

    public const BEING_LOOKED_INTO = 'Something about the payment for your order needs a person to look at it, so that order is no longer in your cart. You do not need to do anything: we will be in touch.';

    public const CANNOT_TAKE_PAYMENT = 'The shop cannot take payments at the moment, so nothing was ordered. Please try again later.';

    public const TOO_MANY_UNPAID = 'Several orders started from your browser or your connection are waiting for payment already. Please finish paying for one of them, or wait until they have run out (about 40 minutes), and then check out again.';

    public const TOO_MANY_TRIES = 'Checking out has been started many times from your connection in the last hour, so this time it was not. Nothing was ordered. Please try again later.';

    public const SHOP_CLOSED = 'The shop is closed at the moment, so nothing was ordered.';

    public const CART_FULL = 'Your cart is full. Please check out, or remove something, before adding more.';

    public const CHOOSE_A_STYLE = 'Please choose a style first.';

    /** A name inside a sentence: "the A4 print of …", not "The A4 print of …". */
    private static function within(?string $what): string
    {
        return $what === null ? 'something in your cart' : (str_starts_with($what, 'The ') ? lcfirst($what) : $what);
    }

    /**
     * NOT_COMPLETED, when "Check out" would now ask her to wait before one of
     * her originals can be held again (heldRecently()): said at once, so
     * that she is not invited to check out and then refused.
     *
     * @param  list<string>  $what  What must wait, each as it may be named.
     */
    public static function notCompletedAndWait(array $what): string
    {
        $minutes = max(1, (int) config('shop.holds.cooldown_minutes'));
        $named = match (count($what)) {
            0 => 'something in your cart',
            1 => self::within($what[0]),
            default => implode(', ', array_map(self::within(...), array_slice($what, 0, -1))).' and '.self::within($what[count($what) - 1]),
        };

        return 'That payment was not completed, and nothing was charged. Your cart is still here. So that others have a chance to buy '.$named.', please wait about '.$minutes.' minutes before checking out with '.(count($what) > 1 ? 'them' : 'it').' again.';
    }

    public static function unavailable(?string $what): string
    {
        return ($what ?? self::NOT_NAMED).' is no longer offered on the site, so it cannot be ordered. Please remove it to go on.';
    }

    public static function sold(?string $what): string
    {
        return ($what ?? self::NOT_NAMED).' has been sold. Please remove it to go on.';
    }

    public static function beingBought(?string $what): string
    {
        return 'Someone is paying for '.self::within($what).' at this moment, so it cannot be ordered just now. If their payment is not completed it becomes available again, usually within the hour.';
    }

    /** Held by the order this same visitor started and has not paid, after she changed her cart. */
    public static function inYourUnpaidOrder(?string $what): string
    {
        return ($what ?? self::NOT_NAMED).' is being kept for the order you started paying for. Finish paying for that order, cancel it, or remove this to go on.';
    }

    public static function soldOut(?string $what): string
    {
        return ($what ?? self::NOT_NAMED).' has sold out. Please remove it to go on.';
    }

    public static function fewerLeft(?string $what, int $left): string
    {
        return 'Only '.$left.' of '.self::within($what).' '.($left === 1 ? 'is' : 'are').' left. Please change how many you would like.';
    }

    public static function priceChanged(?string $what, ?int $wasCents, ?int $nowCents): string
    {
        $what = 'The price of '.self::within($what).' has changed';

        return $wasCents !== null && $nowCents !== null
            ? $what.' from '.Money::cents($wasCents)->formatExact().' to '.Money::cents($nowCents)->formatExact().'. Your cart now shows the new price.'
            : $what.'. Your cart now shows the new price.';
    }

    public static function shippingChanged(?int $wasCents, ?int $nowCents): string
    {
        return $wasCents !== null && $nowCents !== null
            ? 'Shipping has changed from '.Money::cents($wasCents)->formatExact().' to '.Money::cents($nowCents)->formatExact().'. Your cart now shows the new amount.'
            : 'The cost of shipping has changed. Your cart now shows the new amount.';
    }

    public static function heldRecently(?string $what): string
    {
        $minutes = max(1, (int) config('shop.holds.cooldown_minutes'));

        return 'Paying for '.self::within($what).' was started from your browser or your connection a short while ago and not finished. So that others have a chance to buy it, please wait about '.$minutes.' minutes before checking out with it again.';
    }

    /** More of one made-to-order piece than may be ordered at a time. */
    public static function tooMany(?string $what, int $most): string
    {
        return 'Each one is made by hand, so at most '.$most.' of '.self::within($what).' can be ordered at a time. Please change how many you would like.';
    }

    /** A series that was bought directly and is now made by request. */
    public static function needsApproval(?string $what): string
    {
        return ($what ?? self::NOT_NAMED).' is now made by request: Cornelia agrees each one before it is paid for. Please remove it from your cart, and ask for one from its page with “Ask for one”.';
    }

    public static function styleUnavailable(?string $what): string
    {
        return 'The style you chose of '.self::within($what).' is no longer offered. Please remove it, and choose again on its page.';
    }

    /** Never says which word: only that the note cannot be taken as written (D-174). */
    public static function noteRefused(?string $what): string
    {
        return 'About your note with '.self::within($what).': '.CustomerNotes::REFUSED;
    }

    public static function noteNotOffered(?string $what): string
    {
        return 'A note can no longer be added to '.self::within($what).'. Please take your note out to go on.';
    }

    /**
     * One change found when checkout started, as a sentence.
     *
     * @param  string|null  $what  The name of the line it is about, when that may be said.
     */
    public static function explain(LineChange $change, ?string $what): string
    {
        return match ($change->kind) {
            ChangeKind::ShopClosed => self::SHOP_CLOSED,
            ChangeKind::Unavailable => self::unavailable($what),
            ChangeKind::BeingBought => self::beingBought($what),
            ChangeKind::Sold => self::sold($what),
            ChangeKind::SoldOut => self::soldOut($what),
            ChangeKind::FewerLeft => $change->left !== null ? self::fewerLeft($what, $change->left) : self::soldOut($what),
            ChangeKind::PriceChanged => self::priceChanged($what, $change->wasCents, $change->nowCents),
            ChangeKind::ShippingChanged => self::shippingChanged($change->wasCents, $change->nowCents),
            ChangeKind::HeldRecently => self::heldRecently($what),
            ChangeKind::NeedsApproval => self::needsApproval($what),
            ChangeKind::StyleUnavailable => self::styleUnavailable($what),
            ChangeKind::NoteRefused => self::noteRefused($what),
            ChangeKind::NoteNotOffered => self::noteNotOffered($what),
            // Never met from a cart: a quote is paid from its own page.
            ChangeKind::QuoteClosed => 'This quote is no longer open.',
        };
    }
}
