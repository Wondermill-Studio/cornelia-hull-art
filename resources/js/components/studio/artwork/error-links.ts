import { FIELD_IDS, fieldOfError, MORE_DETAILS } from './sections';
import type { ArtworkField, ArtworkValues } from './types';
import type { Missing } from './use-artwork-editor';

/**
 * The server's messages as links to the control each is about:
 * `photos.2.alt_text` leads to the third photo's description.
 */
export function errorLinks(
    errors: Record<string, string>,
    values: ArtworkValues,
): Missing[] {
    const links: Missing[] = [];
    const seen = new Set<string>();

    for (const [key, text] of Object.entries(errors)) {
        if (seen.has(text + key)) {
            continue;
        }

        seen.add(text + key);
        const field = fieldOfError(key);
        const parts = key.split('.');
        let targetId = FIELD_IDS[field] ?? FIELD_IDS.title;

        if (field === 'photos' && parts.length >= 3) {
            const item = values.photos[Number(parts[1])];

            if (item) {
                targetId =
                    parts[2] === 'label'
                        ? `photo-${item.id}-label`
                        : parts[2] === 'caption'
                          ? `photo-${item.id}-caption`
                          : parts[2] === 'face'
                            ? `photo-${item.id}-side`
                            : `photo-${item.id}-alt`;
            }
        }

        if (field === 'prints' && parts.length >= 3) {
            targetId = `print-${parts[1]}-${parts[2]}`;
        }

        links.push({ key, text, field: field as ArtworkField, targetId });
    }

    return links;
}

/** Moves the focus to a control, opening Private note first if it is there. */
export function goToField(
    item: Pick<Missing, 'field' | 'targetId'>,
    openMore: () => void,
): void {
    if (MORE_DETAILS.includes(item.field)) {
        openMore();
    }

    // After whatever had to open has opened.
    window.requestAnimationFrame(() => {
        window.requestAnimationFrame(() => {
            const element = document.getElementById(item.targetId);
            element?.focus({ preventScroll: true });
            element?.scrollIntoView({ block: 'center' });
        });
    });
}
