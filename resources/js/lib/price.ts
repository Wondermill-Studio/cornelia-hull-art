/**
 * Prices as she types them, in dollars, read exactly as the server reads
 * them (App\Saving\ArtworkForm::cents and its checks): digits, with commas
 * only between groups of three ("1,200"), up to two figures of cents after
 * a point, and a leading $ and spaces allowed. Anything else, a decimal
 * comma ("12,50") above all, is refused rather than guessed at.
 */

const PRICE = /^(?:\d{1,3}(?:,\d{3})*|\d+)(?:\.\d{1,2})?$/;

/** The highest price the studio takes, in dollars (ArtworkForm::PRICE_MAX_DOLLARS). */
export const PRICE_MAX_DOLLARS = 1_000_000;

export const DECIMAL_COMMA = 'Use a point before the cents, such as 12.50.';

export const OVER_THE_LIMIT = `The price must be ${PRICE_MAX_DOLLARS.toLocaleString('en-US')} or less.`;

/** What she typed without a leading $ and the spaces around it. */
function priceText(typed: string): string {
    return typed.replace(/^[\s ]*\$?[\s ]*|[\s ]+$/g, '');
}

/** Whole cents, or null when it is empty or not a price. */
export function cents(typed: string): number | null {
    const text = priceText(typed);

    if (text === '' || !PRICE.test(text)) {
        return null;
    }

    const [whole, fraction = ''] = text.replace(/,/g, '').split('.');

    if (whole.replace(/^0+/, '').length > 12) {
        return null;
    }

    return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
}

/**
 * Why what she typed is not a price, in the server's words, or null when
 * it is one (or empty). `notAPrice` is the general message, with its example.
 */
export function priceProblem(typed: string, notAPrice: string): string | null {
    const text = priceText(typed);

    if (text === '') {
        return null;
    }

    if (!PRICE.test(text)) {
        return /^\d+,\d{1,2}$/.test(text) ? DECIMAL_COMMA : notAPrice;
    }

    const amount = cents(text);

    return amount === null || amount > PRICE_MAX_DOLLARS * 100
        ? OVER_THE_LIMIT
        : null;
}

/**
 * An amount as the server writes it where amounts are added up
 * (App\Shop\Money::formatExact): always with cents, "$1,515.00".
 */
export function dollarsExact(amount: number): string {
    const whole = Math.trunc(Math.abs(amount) / 100).toLocaleString('en-US');
    const fraction = String(Math.abs(amount) % 100).padStart(2, '0');

    return `${amount < 0 ? '-' : ''}$${whole}.${fraction}`;
}
