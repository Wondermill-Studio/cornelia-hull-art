import type { ComponentProps } from 'react';

type InfoMarkProps = Omit<ComponentProps<'svg'>, 'viewBox' | 'children'> & {
    /** Without its circle, where what it lies on is one already. */
    bare?: boolean;
};

/**
 * A lowercase "i" with the serifs of the site's headings, in a circle: for
 * the words about a piece. Drawn, not set in type, so that it is the same
 * in every theme and sits in the middle of its circle. It takes the
 * colour of the text around it.
 */
export function InfoMark({ bare = false, ...props }: InfoMarkProps) {
    return (
        <svg
            viewBox={bare ? '5 5 14 14' : '0 0 24 24'}
            fill="none"
            aria-hidden="true"
            focusable="false"
            {...props}
        >
            {!bare && (
                <circle
                    cx="12"
                    cy="12"
                    r="9.75"
                    stroke="currentColor"
                    strokeWidth="1.5"
                />
            )}
            <circle cx="11.9" cy="7.55" r="1.2" fill="currentColor" />
            <path
                d="M9.7 10.75 L12.95 10.2 V15.7 C12.95 16.35 13.2 16.55 14.4 16.65 V17.2 H9.75 V16.65 C10.95 16.55 11.2 16.35 11.2 15.7 V12.1 C11.2 11.5 10.95 11.35 9.7 11.35 Z"
                fill="currentColor"
            />
        </svg>
    );
}
