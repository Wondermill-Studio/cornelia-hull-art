import { RichTextContent } from './rich-text-content';
import type { RichTextBlock, RichTextContentProps } from './types';

function attribute(value: string | number): string {
    return String(value)
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

/** How wide a picture is shown, for the browser's choice among its sizes. */
const SIZES = '(min-width: 48rem) 42rem, 100vw';

/**
 * Rich text with its pictures, from the blocks App\Pages\PageBodyRenderer
 * makes (forSite() for the public site, forStudio() for "How it will
 * look"). Text blocks were cleaned on the server when they were saved;
 * every address in a picture block was decided there. Pictures are shown
 * whole, at their own shape, never wider than the text or than their own
 * largest size, and never taller than the window (rich-text.css).
 *
 * Import it by its own path on public pages, like RichTextContent.
 */
export function RichTextBlocks({
    blocks,
    ...props
}: { blocks: RichTextBlock[] | null | undefined } & Omit<
    RichTextContentProps,
    'html'
>) {
    const html = (blocks ?? [])
        .map((block) =>
            block.type === 'text'
                ? block.html
                : `<figure data-photo="${attribute(block.photo)}"><img src="${attribute(block.src)}" srcset="${attribute(block.srcset)}" sizes="${SIZES}" width="${attribute(block.width)}" height="${attribute(block.height)}" alt="${attribute(block.alt)}" loading="lazy" decoding="async">${
                      block.caption
                          ? `<figcaption>${attribute(block.caption)}</figcaption>`
                          : ''
                  }</figure>`,
        )
        .join('');

    return <RichTextContent {...props} html={html} />;
}
