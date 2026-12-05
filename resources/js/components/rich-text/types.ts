import type { AriaAttributes, ComponentProps } from 'react';

/**
 * A group of editing controls. Only the groups listed in `features` are shown
 * in the toolbar, and only the content they produce survives in the editor.
 */
export type RichTextFeature =
    /** Heading and Subheading (h2 and h3 only). */
    | 'headings'
    | 'bold'
    | 'italic'
    | 'bulletList'
    | 'orderedList'
    | 'blockquote'
    | 'link'
    /** Pictures. The button also needs the `onImageUpload` prop. */
    | 'image'
    | 'undoRedo';

/** Named feature sets: `default` is everything, `minimal` is bold, italic, link. */
export type RichTextPreset = 'default' | 'minimal';

export type RichTextFeatures = RichTextPreset | readonly RichTextFeature[];

/** What `onImageUpload` must resolve with once the file is stored. */
export type RichTextImageUploadResult = {
    /** Public URL of the stored image: relative (`/storage/...`) or https. */
    url: string;
    /** Optional fallback alt text, used only if the person left the field empty. */
    alt?: string;
};

export type RichTextImageUpload = (
    file: File,
) => Promise<RichTextImageUploadResult>;

export type RichTextEditorProps = Pick<
    AriaAttributes,
    'aria-label' | 'aria-labelledby' | 'aria-describedby'
> & {
    /** Current HTML. Controlled: keep it in state and update it from `onChange`. */
    value: string;
    /** Called with the new HTML on every edit. An empty document gives `''`. */
    onChange?: (html: string) => void;
    /**
     * Which controls to offer. A preset name or a list of features.
     * Read when the editor is created; changing it re-creates the editor.
     * @default 'default'
     */
    features?: RichTextFeatures;
    /**
     * Form field name. When set, a hidden input carrying the HTML is rendered,
     * so the editor works inside a plain form or an Inertia `<Form>`.
     */
    name?: string;
    /** Id placed on the editable area (what a screen reader focuses). */
    id?: string;
    placeholder?: string;
    disabled?: boolean;
    /** Show error styling and mark the field as invalid for assistive tech. */
    invalid?: boolean;
    /** Minimum height of the writing area: a number of pixels or a CSS length. @default '12rem' */
    minHeight?: number | string;
    /** Hard limit on the number of text characters. Shows a live counter. */
    maxLength?: number;
    /** Show a text label next to each toolbar icon. @default true */
    showLabels?: boolean;
    /**
     * Stores a picture and returns its URL. The picture button is only shown
     * when this is provided (and `image` is among the features).
     */
    onImageUpload?: RichTextImageUpload;
    className?: string;
};

export type RichTextContentProps = {
    /**
     * HTML to display. It MUST have been sanitized on the server (see
     * `App\Support\RichText::clean`) because it is inserted without escaping.
     */
    html: string | null | undefined;
    className?: string;
} & Omit<
    ComponentProps<'div'>,
    'children' | 'dangerouslySetInnerHTML' | 'className'
>;
