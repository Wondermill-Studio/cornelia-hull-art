import type { ReactNode } from 'react';
import { Eyebrow } from '@/components/site/eyebrow';
import { cn } from '@/lib/utils';

type HeadingLevel = 1 | 2 | 3 | 4;

const sizes: Record<HeadingLevel, string> = {
    1: 'text-h1',
    2: 'text-h2',
    3: 'text-h3',
    4: 'text-h4',
};

type SectionHeadingProps = {
    title: ReactNode;
    eyebrow?: ReactNode;
    /** A sentence or two under the heading, in muted body text. */
    lead?: ReactNode;
    /** The heading element: h1–h4. Defaults to h2. */
    level?: HeadingLevel;
    /** Type size, when it should differ from the level's (e.g. a small h1). */
    size?: HeadingLevel;
    align?: 'start' | 'center';
    /** id for the heading, to label its section with aria-labelledby. */
    id?: string;
    className?: string;
};

/** Eyebrow, heading and optional lead, as used at the top of a section. */
export function SectionHeading({
    title,
    eyebrow,
    lead,
    level = 2,
    size,
    align = 'start',
    id,
    className,
}: SectionHeadingProps) {
    const Heading = `h${level}` as const;

    return (
        <div
            className={cn(
                'flex flex-col gap-4',
                align === 'center' && 'items-center text-center',
                className,
            )}
        >
            {eyebrow && <Eyebrow>{eyebrow}</Eyebrow>}
            <Heading
                id={id}
                className={cn('text-balance', sizes[size ?? level])}
            >
                {title}
            </Heading>
            {lead && (
                <p className="max-w-prose text-body text-muted-foreground">
                    {lead}
                </p>
            )}
        </div>
    );
}
