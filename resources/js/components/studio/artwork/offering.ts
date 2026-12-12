import type { ArtworkValues } from './types';

/**
 * The selling section's one question, answered from the two stored facts.
 *
 * How a piece is sold (`sales_method`) and whether it can be had
 * (`availability`) stay two fields of the save contract (D-178). The form
 * only asks about them together: "Shown only / Not for sale" or "For sale".
 * Nothing here runs unless she answers the question, so a piece that is
 * opened and saved keeps exactly what it had.
 *
 * App\Support\Studio\ArtworkSummary::isForSale() holds the same rule for
 * the list.
 */
export type Offering = 'shown' | 'for_sale';

type SellingValues = Pick<ArtworkValues, 'sales_method' | 'availability'>;

/**
 * "For sale" is a piece offered at a set price that is not marked not for
 * sale: available, on hold for a buyer, or sold. Anything else is "Shown
 * only / Not for sale".
 *
 * An auction would be a second way of being for sale: another
 * `sales_method` that counts here, chosen under "For sale" (see the place
 * kept for it in SellingFields). Nothing is built for it.
 */
export function offeringOf(values: SellingValues): Offering {
    return values.sales_method === 'fixed_price' &&
        values.availability !== 'not_for_sale'
        ? 'for_sale'
        : 'shown';
}

/**
 * What answering the question changes.
 *
 * - "For sale": sold at a set price; a piece that was not for sale becomes
 *   available. One already available, on hold or sold stays as it is.
 * - "Shown only / Not for sale": shown only; a piece that was available is
 *   no longer (it is not offered). Sold stays sold, a fact and part of the
 *   sales history; on hold is the shop's, and is not offered this choice.
 */
export function chooseOffering(
    values: SellingValues,
    choice: Offering,
): SellingValues {
    if (choice === 'for_sale') {
        return {
            sales_method: 'fixed_price',
            availability:
                values.availability === 'not_for_sale'
                    ? 'available'
                    : values.availability,
        };
    }

    return {
        sales_method: 'display_only',
        availability:
            values.availability === 'available'
                ? 'not_for_sale'
                : values.availability,
    };
}

/** The one line that says how the original is offered, for the review. */
export function offeringSummary(
    values: SellingValues & Pick<ArtworkValues, 'price'>,
): string {
    if (offeringOf(values) === 'shown') {
        return 'Shown only: not for sale, with no price on your site';
    }

    const price = values.price.trim() !== '' ? `, $${values.price.trim()}` : '';

    switch (values.availability) {
        case 'sold':
            return `For sale, and marked Sold${price}`;
        case 'on_hold':
            return `For sale, on hold for a buyer${price}`;
        default:
            return `For sale, Available${price}`;
    }
}
