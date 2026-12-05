import type { InertiaLinkProps } from '@inertiajs/react';
import { clsx } from 'clsx';
import type { ClassValue } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

// Teach tailwind-merge the site's named tokens (resources/css/app.css), so
// e.g. `text-h2` is kept as a font size next to a `text-*` colour.
const twMerge = extendTailwindMerge({
    extend: {
        theme: {
            text: [
                'display',
                'h1',
                'h2',
                'h3',
                'h4',
                'lead',
                'body',
                'small',
                'caption',
            ],
            font: ['heading', 'body'],
            tracking: ['eyebrow', 'caps'],
            radius: ['panel', 'tile'],
            blur: ['glass', 'header'],
        },
    },
});

export function cn(...inputs: ClassValue[]) {
    return twMerge(clsx(inputs));
}

export function toUrl(url: NonNullable<InertiaLinkProps['href']>): string {
    return typeof url === 'string' ? url : url.url;
}
