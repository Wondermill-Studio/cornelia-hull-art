import { cn } from '@/lib/utils';
import type { RichTextContentProps } from './types';
import './rich-text.css';

/**
 * Read-only display of rich text, styled exactly like the editor.
 *
 * SECURITY: `html` is inserted without escaping. Only pass HTML that was
 * sanitized on the server when it was saved, with `App\Support\RichText::clean()`.
 * Never pass user-submitted or unsanitized HTML.
 */
export function RichTextContent({
    html,
    className,
    ...props
}: RichTextContentProps) {
    if (!html) {
        return null;
    }

    return (
        <div
            {...props}
            className={cn('rich-text', className)}
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}
