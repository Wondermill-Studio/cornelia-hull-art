import type {
    RichTextFeature,
    RichTextFeatures,
    RichTextPreset,
} from './types';

export const RICH_TEXT_PRESETS: Record<
    RichTextPreset,
    readonly RichTextFeature[]
> = {
    default: [
        'headings',
        'bold',
        'italic',
        'bulletList',
        'orderedList',
        'blockquote',
        'link',
        'image',
        'undoRedo',
    ],
    minimal: ['bold', 'italic', 'link'],
};

export function resolveFeatures(
    features: RichTextFeatures = 'default',
): ReadonlySet<RichTextFeature> {
    return new Set(
        typeof features === 'string' ? RICH_TEXT_PRESETS[features] : features,
    );
}
