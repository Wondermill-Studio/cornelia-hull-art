<?php

namespace App\Payments;

/**
 * Why a provider refused outright to make a payment page, in the site's
 * own words. This, and never the provider's sentence, is what is stored
 * with the checkout: a provider's sentence can quote what it was sent.
 * An adapter that cannot tell says "other" and logs what it was told.
 */
enum RefusalCode: string
{
    case NothingToPay = 'nothing_to_pay';
    case CurrencyNotAccepted = 'currency_not_accepted';
    case CountryNotAccepted = 'country_not_accepted';
    case ClosesTooSoon = 'closes_too_soon';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::NothingToPay => 'There was nothing to pay for',
            self::CurrencyNotAccepted => 'The payment provider does not take that currency',
            self::CountryNotAccepted => 'The payment provider does not accept that country',
            self::ClosesTooSoon => 'The payment page was asked to close too soon',
            self::Other => 'The payment provider refused to make a payment page',
        };
    }
}
