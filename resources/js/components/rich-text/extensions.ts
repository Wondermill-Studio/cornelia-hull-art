import Image from '@tiptap/extension-image';
import Placeholder from '@tiptap/extension-placeholder';
import { Extension } from '@tiptap/react';
import type { Extensions } from '@tiptap/react';
import { CharacterCount } from '@tiptap/extensions';
import StarterKit from '@tiptap/starter-kit';
import { isAllowedLinkHref } from './link-utils';
import type { RichTextFeature } from './types';

type BuildOptions = {
    features: ReadonlySet<RichTextFeature>;
    placeholder?: string;
    maxLength?: number;
    /** Called for the Ctrl/Cmd+K shortcut. */
    onLinkShortcut: () => void;
};

/**
 * The Tiptap extensions for a feature set. Anything not listed here (code,
 * strikethrough, rules, tables, ...) cannot be produced or pasted, which keeps
 * the output inside what `App\Support\RichText` allows.
 */
export function buildExtensions({
    features,
    placeholder,
    maxLength,
    onLinkShortcut,
}: BuildOptions): Extensions {
    const has = (feature: RichTextFeature) => features.has(feature);
    const hasList = has('bulletList') || has('orderedList');

    const extensions: Extensions = [
        StarterKit.configure({
            heading: has('headings') ? { levels: [2, 3] } : false,
            bold: has('bold') ? {} : false,
            italic: has('italic') ? {} : false,
            bulletList: has('bulletList') ? {} : false,
            orderedList: has('orderedList') ? {} : false,
            listItem: hasList ? {} : false,
            listKeymap: hasList ? {} : false,
            blockquote: has('blockquote') ? {} : false,
            undoRedo: has('undoRedo') ? {} : false,
            link: has('link')
                ? {
                      // Links are edited through the dialog, never followed.
                      openOnClick: false,
                      HTMLAttributes: {
                          target: null,
                          rel: 'noopener noreferrer',
                          class: null,
                      },
                      isAllowedUri: (url) => isAllowedLinkHref(url),
                  }
                : false,
            code: false,
            codeBlock: false,
            horizontalRule: false,
            strike: false,
            underline: false,
        }),
    ];

    if (has('image')) {
        // Included even without an upload handler so existing pictures are
        // kept when content is loaded. Base64 pictures are never accepted.
        extensions.push(Image.configure({ allowBase64: false }));
    }

    if (placeholder) {
        extensions.push(Placeholder.configure({ placeholder }));
    }

    if (maxLength !== undefined) {
        extensions.push(CharacterCount.configure({ limit: maxLength }));
    }

    if (has('link')) {
        extensions.push(
            Extension.create({
                name: 'linkShortcut',
                addKeyboardShortcuts() {
                    return {
                        'Mod-k': () => {
                            onLinkShortcut();

                            return true;
                        },
                    };
                },
            }),
        );
    }

    return extensions;
}
